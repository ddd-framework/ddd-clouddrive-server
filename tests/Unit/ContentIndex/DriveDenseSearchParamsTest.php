<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexQuery;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveQdrantContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveSparseTextEncoder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * 3.15.6: the meaning candidates are found as an exact search finds them. Up to 3.15.5 the engine ranked them by its
 * int8 copy of the vectors only; a query whose best passage is about 0.3–0.45 lost that passage to near neighbours, so
 * a file was found in one run and missed in the next (field: the same query lost the right file at 0.396 while the
 * file's passages all had their vectors). Measured on 60k passages: top-1 as exact 100/120 before, 120/120 with
 * `hnsw_ef` 512 and oversampling 3 with rescore.
 */
class DriveDenseSearchParamsTest extends TestCase
{
    public function testTheMeaningQueryAsksForBreadthAndRescoringByTheFullVectors(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        $this->assertSame([512, 3.0, false], [$settings->denseSearchHnswEf, $settings->denseSearchOversampling, $settings->isDenseSearchExact]);
        $driveIndexQuery = static::buildQuery($settings);
        $this->assertSame(['hnsw_ef' => 512, 'quantization' => ['rescore' => true, 'oversampling' => 3.0]], DriveQdrantContentIndex::buildDenseSearchParams($driveIndexQuery));

        $exact = static::buildQuery(DriveContentIndexSettings::fromArray(['denseSearch' => ['exact' => true]]));
        $this->assertSame(['exact' => true], DriveQdrantContentIndex::buildDenseSearchParams($exact));
        $engineDefaults = static::buildQuery(DriveContentIndexSettings::fromArray(['denseSearch' => ['hnswEf' => 0, 'oversampling' => 0]]));
        $this->assertSame([], DriveQdrantContentIndex::buildDenseSearchParams($engineDefaults), '0: the engine defaults, as up to 3.15.5');
    }

    public function testOnlyTheMeaningRequestCarriesTheParameters(): void
    {
        $requestBodies = [];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requestBodies): MockResponse {
            $requestBodies[] = json_decode((string)($options['body'] ?? 'null'), true);
            return new MockResponse((string)json_encode(['result' => ['groups' => []]]));
        });
        $driveQdrantContentIndex = new DriveQdrantContentIndex('http://qdrant.test', null, 'drive_tenant_a_a', 'tenant-a');
        $driveQdrantContentIndex->setHttpClient($mockHttpClient);
        $driveQdrantContentIndex->query(static::buildQuery(DriveContentIndexSettings::fromArray([])));
        $paramsByVectorName = [];
        foreach ($requestBodies as $requestBody) {
            $paramsByVectorName[$requestBody['using']] = $requestBody['params'] ?? null;
        }
        $this->assertSame(['hnsw_ef' => 512, 'quantization' => ['rescore' => true, 'oversampling' => 3.0]], $paramsByVectorName['dense'] ?? null);
        $this->assertNull($paramsByVectorName['sparse'] ?? null, 'the words have no int8 copy');
    }

    protected static function buildQuery(DriveContentIndexSettings $driveContentIndexSettings): DriveIndexQuery
    {
        $driveIndexQuery = new DriveIndexQuery();
        $driveIndexQuery->tenantId = 'tenant-a';
        $driveIndexQuery->driveSpaceIds = [1];
        $driveIndexQuery->sparseVector = DriveSparseTextEncoder::encodeQuery('heat pump');
        $driveIndexQuery->denseVector = [0.1, 0.2, 0.3];
        $driveIndexQuery->denseHnswEf = $driveContentIndexSettings->denseSearchHnswEf;
        $driveIndexQuery->denseOversampling = $driveContentIndexSettings->denseSearchOversampling;
        $driveIndexQuery->isDenseExact = $driveContentIndexSettings->isDenseSearchExact;
        return $driveIndexQuery;
    }
}
