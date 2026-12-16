<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextChunker;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveStoreProbeService;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Infrastructure\ObjectStorage\S3CompatibleObjectStorage;
use DDD\Tests\CloudDriveServer\Integration\Search\ContentSearchPassagesBudgetTest;
use DDD\Tests\CloudDriveServer\Support\GivenHttpClientDriveDocumentTextService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * The passages' stored-text reads on an S3 store (SeaweedFS of tests/Integration/docker-compose.yml, profile `store`,
 * with DDD_CLOUDDRIVE_SERVER_TEST_S3=1): presigned ranged GETs, all at once; a text longer than the cap arrives cut and
 * still gives its first page; a missing object is null; a passage window (3.20.0) is read by its byte range alone.
 */
class StoredTextReadsFromS3Test extends TestCase
{
    public function testStoredTextsAreReadRangedAndAtOnce(): void
    {
        if (getenv('DDD_CLOUDDRIVE_SERVER_TEST_S3') !== '1') {
            $this->markTestSkipped('Needs the S3 store of tests/Integration/docker-compose.yml (profile store) and DDD_CLOUDDRIVE_SERVER_TEST_S3=1.');
        }
        $bucket = 'texts-' . bin2hex(random_bytes(4));
        $objectStorageSettings = new ObjectStorageSettings(
            name: 'texts',
            driver: ObjectStorageSettings::DRIVER_S3,
            endpoint: 'http://127.0.0.1:' . (getenv('DDD_CLOUDDRIVE_SERVER_TEST_S3_PORT') ?: '9215'),
            bucket: $bucket,
            accessKey: StoreProbeTest::S3_ACCESS_KEY,
            secretKey: StoreProbeTest::S3_SECRET_KEY,
            pathStyle: true,
        );
        DriveStoreProbeService::createS3Client($objectStorageSettings)->createBucket(['Bucket' => $bucket])->resolve();
        $objectStorage = S3CompatibleObjectStorage::fromSettings($objectStorageSettings);
        $textsByKey = [];
        for ($textNumber = 0; $textNumber < 20; $textNumber++) {
            $textKey = 'blobs/' . $textNumber . '.index-text.json';
            $pageText = $textNumber % 2 === 0 ? ContentSearchPassagesBudgetTest::buildLongLineHtml(50_000 + $textNumber * 20_000, $textNumber) : ContentSearchPassagesBudgetTest::buildMinifiedJson(50_000 + $textNumber * 20_000, $textNumber);
            $textsByKey[$textKey] = DriveDocumentText::forPages([$pageText]);
            $objectStorage->putObject($textKey, $textsByKey[$textKey]->toStoredJson(), 'application/json');
        }
        $maxBytes = 256 * 1024;
        $driveDocumentTextService = new GivenHttpClientDriveDocumentTextService(HttpClient::create([], 32));
        $startedAt = hrtime(true);
        $storedBytesByKey = $driveDocumentTextService->readTextObjectsWithinDeadlineForTest($objectStorage, [...array_keys($textsByKey), 'blobs/missing.index-text.json'], hrtime(true) + 5_000_000_000, $maxBytes);
        $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;
        fwrite(STDERR, sprintf("\n[s3 stored texts] 20 texts of 50 to 430 KB read in %d ms\n", $elapsedMilliseconds));
        $this->assertArrayHasKey('blobs/missing.index-text.json', $storedBytesByKey);
        $this->assertNull($storedBytesByKey['blobs/missing.index-text.json']);
        foreach ($textsByKey as $textKey => $driveDocumentText) {
            $storedBytes = $storedBytesByKey[$textKey] ?? null;
            $this->assertIsString($storedBytes, $textKey);
            $this->assertLessThanOrEqual($maxBytes, strlen($storedBytes));
            $readText = DriveDocumentText::fromStoredJsonPrefix($storedBytes);
            $this->assertNotNull($readText, $textKey);
            $this->assertSame($driveDocumentText->textSha256, $readText->textSha256);
            $this->assertSame(strlen($driveDocumentText->toStoredJson()) > $maxBytes, $readText->isCutByReadCap, $textKey);
            $this->assertTrue(str_starts_with($driveDocumentText->getJoinedText(), $readText->getJoinedText()), $textKey);
        }
        $this->assertLessThan(5000, $elapsedMilliseconds);

        // 3.20.0: the passage windows of the same texts, one ranged GET each, a few hundred bytes instead of 256 KiB
        $textKeysByReadId = [];
        $byteStartsByReadId = [];
        $byteLengthsByReadId = [];
        $expectedPassagesByReadId = [];
        foreach ($textsByKey as $textKey => $driveDocumentText) {
            $storedJson = $driveDocumentText->toStoredJson();
            $readText = DriveDocumentText::fromStoredJson($storedJson);
            $readText->rememberStoredJson($storedJson);
            $driveTextChunks = DriveTextChunker::chunkText($readText, 1200, 15, 400);
            $lastChunk = $driveTextChunks->getElements()[$driveTextChunks->count() - 1];
            $driveTextPassageWindow = $readText->findPassageWindowsOfChunks($driveTextChunks, DriveContentSearchService::PASSAGE_CHARACTERS)->findWindowOfChunk($lastChunk->chunkNumber);
            $this->assertNotNull($driveTextPassageWindow);
            $readId = (string)count($textKeysByReadId);
            $textKeysByReadId[$readId] = $textKey;
            $byteStartsByReadId[$readId] = $driveTextPassageWindow->byteStart;
            $byteLengthsByReadId[$readId] = $driveTextPassageWindow->byteLength;
            $expectedPassagesByReadId[$readId] = [$driveTextPassageWindow, $lastChunk, $readText->findPassage($lastChunk->textStart, $lastChunk->textLength, DriveContentSearchService::PASSAGE_CHARACTERS)];
        }
        $startedAt = hrtime(true);
        $windowBytesByReadId = $driveDocumentTextService->readTextObjectRangesWithinDeadlineForTest($objectStorage, $textKeysByReadId, $byteStartsByReadId, $byteLengthsByReadId, hrtime(true) + 5_000_000_000);
        fwrite(STDERR, sprintf("[s3 passage windows] 20 windows of %d bytes in all read in %d ms\n", array_sum($byteLengthsByReadId), (hrtime(true) - $startedAt) / 1e6));
        foreach ($expectedPassagesByReadId as $readId => [$driveTextPassageWindow, $lastChunk, $expectedPassage]) {
            $windowText = $driveTextPassageWindow->findWindowTextOfStoredBytes((string)($windowBytesByReadId[$readId] ?? ''));
            $this->assertIsString($windowText, (string)$readId);
            $this->assertSame($expectedPassage, DriveDocumentText::findPassageInWindow($windowText, $driveTextPassageWindow->textStart, $lastChunk->textStart, $lastChunk->textLength, DriveContentSearchService::PASSAGE_CHARACTERS));
        }
    }
}
