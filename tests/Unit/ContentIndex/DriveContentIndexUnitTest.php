<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoint;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexQuery;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveQdrantContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveSparseTextEncoder;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextChunker;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The content index's pure parts: settings and place rules, the word encoder, the passages, the stored text, the
 * fusion and, above all, the tenant fence of the engine adapter (every request filtered by tenant, a foreign hit dropped).
 */
class DriveContentIndexUnitTest extends TestCase
{
    public function testSettingsAndPlaceRules(): void
    {
        $settings = DriveContentIndexSettings::fromArray([
            'enabled' => true, 'engine' => 'qdrant', 'collectionPrefix' => 'Bad Prefix!',
            'depthRules' => [['audience' => 'SHARED', 'depth' => 'facts'], ['rootFolder' => 'private', 'depth' => 'off'], ['spaceKind' => 'archive', 'depth' => 'nonsense']],
            'defaultDepth' => 'content',
        ]);
        $this->assertTrue($settings->isActive());
        $this->assertSame('drive', $settings->collectionPrefix, 'an invalid prefix falls back');
        $this->assertSame('drive_tenant_a_a', $settings->buildCollectionName('tenant-a'));
        $this->assertSame('facts', $settings->findDepth('default', 'SHARED', null, false));
        $this->assertSame('off', $settings->findDepth('default', 'INTERNAL', 'private', false));
        $this->assertSame('off', $settings->findDepth('archive', 'INTERNAL', null, false), 'an unknown depth is off');
        $this->assertSame('content', $settings->findDepth('default', 'INTERNAL', 'reports', false));
        $this->assertSame('off', $settings->findDepth('default', 'INTERNAL', 'reports', true), 'system nodes are never indexed');
        $this->assertFalse(DriveContentIndexSettings::fromArray(['enabled' => true])->isActive(), 'no engine, no index');
        $this->assertFalse(DriveContentIndexSettings::fromArray([])->isActive());
        $this->assertNotSame($settings->getEmbeddingProfileKey(), DriveContentIndexSettings::fromArray(['embedder' => ['model' => 'other']])->getEmbeddingProfileKey());
    }

    public function testTheWordEncoderFoldsCaseAndAccents(): void
    {
        $this->assertSame(DriveSparseTextEncoder::tokenize('Äpfel ÜBER Straße'), DriveSparseTextEncoder::tokenize('apfel uber strasse'));
        $sparseVector = DriveSparseTextEncoder::encode('heat pump heat');
        $this->assertCount(2, $sparseVector->indices);
        $this->assertSame(count($sparseVector->indices), count($sparseVector->values));
        $this->assertSame(DriveSparseTextEncoder::findTermId('heat'), DriveSparseTextEncoder::findTermId('heat'));
        $this->assertTrue(DriveSparseTextEncoder::encode('')->isEmpty());
    }

    public function testPassagesKeepTheirPageAndOffsets(): void
    {
        $driveDocumentText = DriveDocumentText::forPages([str_repeat('Alpha beta gamma. ', 100), 'Second page sentence about invoices.']);
        $driveTextChunks = DriveTextChunker::chunkText($driveDocumentText, 500, 15, 100);
        $this->assertGreaterThan(2, $driveTextChunks->count());
        $lastChunk = array_values($driveTextChunks->getElements())[$driveTextChunks->count() - 1];
        $this->assertSame(2, $lastChunk->page);
        $this->assertStringContainsString('invoices', $driveDocumentText->findPassage($lastChunk->textStart, $lastChunk->textLength));
        $this->assertTrue(DriveTextChunker::chunkText($driveDocumentText, 500, 15, 1)->isCut);
        $stored = DriveDocumentText::fromStoredJson($driveDocumentText->toStoredJson());
        $this->assertSame($driveDocumentText->textSha256, $stored?->textSha256);
        $this->assertNull(DriveDocumentText::fromStoredJson('not json'));
    }

    public function testTextBytesBecomeUtf8(): void
    {
        $this->assertSame('Grüße', DriveDocumentTextService::convertToUtf8("\xEF\xBB\xBFGrüße"));
        $this->assertSame('Grüße', DriveDocumentTextService::convertToUtf8("Gr\xFC\xDFe"), 'Windows-1252');
        $this->assertSame('Gr', DriveDocumentTextService::convertToUtf8(substr('Grü', 0, 3)), 'a character cut by a capped read is dropped');
    }

    public function testFusionAndMatchKinds(): void
    {
        $fusedScores = DriveContentSearchService::fuseRanks([7, 8], [8, 9], 1.0, 1.5);
        $this->assertSame([8, 9, 7], array_keys($fusedScores), 'found by both first, then the weighted name rank');
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_NAME, DriveContentSearchService::findMatchedBy(null));
        $driveIndexHit = new DriveIndexHit();
        $driveIndexHit->isDenseMatch = true;
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_MEANING, DriveContentSearchService::findMatchedBy($driveIndexHit));
        $driveIndexHit->isSparseMatch = true;
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_WORDS, DriveContentSearchService::findMatchedBy($driveIndexHit));
        $this->assertNotSame(DriveIndexPoint::buildPointId('a', 1, 'CONTENT', 0), DriveIndexPoint::buildPointId('b', 1, 'CONTENT', 0), 'point ids differ per tenant');
    }

    public function testEveryEngineRequestIsFilteredByTheTenantAndForeignHitsAreDropped(): void
    {
        $requestBodies = [];
        $answers = [
            // sparse ranking: one own hit, one of another tenant
            ['result' => ['groups' => [
                ['id' => 5, 'hits' => [['id' => 'p1', 'score' => 3.0, 'payload' => ['tenantId' => 'tenant-a', 'driveNodeId' => 5, 'driveSpaceId' => 1, 'kind' => 'CONTENT']]]],
                ['id' => 6, 'hits' => [['id' => 'p2', 'score' => 2.0, 'payload' => ['tenantId' => 'tenant-b', 'driveNodeId' => 6, 'driveSpaceId' => 1, 'kind' => 'CONTENT']]]],
            ]]],
        ];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requestBodies, &$answers): MockResponse {
            $requestBodies[] = json_decode((string)($options['body'] ?? 'null'), true);
            return new MockResponse((string)json_encode(array_shift($answers) ?? ['result' => true]));
        });
        $driveQdrantContentIndex = new DriveQdrantContentIndex('http://qdrant.test', null, 'drive_tenant_a_a', 'tenant-a');
        $driveQdrantContentIndex->setHttpClient($mockHttpClient);
        $driveIndexQuery = new DriveIndexQuery();
        $driveIndexQuery->tenantId = 'tenant-a';
        $driveIndexQuery->driveSpaceIds = [1];
        $driveIndexQuery->sparseVector = DriveSparseTextEncoder::encode('heat pump');
        $driveIndexHits = $driveQdrantContentIndex->query($driveIndexQuery);
        $this->assertSame([5], array_map(static fn (DriveIndexHit $driveIndexHit): int => $driveIndexHit->payload->driveNodeId, array_values($driveIndexHits->getElements())));
        $driveQdrantContentIndex->deletePointsOfNode(5);
        $driveQdrantContentIndex->deletePointsOfSpace(1);
        $driveQdrantContentIndex->countPointsOfNode(5);
        foreach ($requestBodies as $requestBody) {
            $this->assertSame(['key' => 'tenantId', 'match' => ['value' => 'tenant-a']], $requestBody['filter']['must'][0] ?? null, 'the tenant is the first must-condition: ' . json_encode($requestBody));
        }
        $this->expectException(DriveContentIndexUnavailableException::class);
        new DriveQdrantContentIndex('http://qdrant.test', null, 'drive__a', '');
    }
}
