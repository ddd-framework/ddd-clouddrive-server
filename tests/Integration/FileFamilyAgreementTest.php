<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveFileFamily;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Unit\DriveFileFamilyTest;

/**
 * The SQL family condition (`families` filter, C19 counts, the kind order) and `DriveFileFamily::findFamily()` (the
 * list items' `family`) agree over the (content type, name) rows of {@see DriveFileFamilyTest::FAMILY_CASES}; a
 * rename changes the family under the stored type (the family is derived at read time, nothing stores it).
 */
class FileFamilyAgreementTest extends ServerApiTestCase
{
    protected int $driveSpaceId;

    /** @var array<string, mixed> */
    protected array $claims;

    protected function setUp(): void
    {
        parent::setUp();
        $space = $this->createSpace('families', ['families']);
        $this->driveSpaceId = (int)$space['id'];
        $this->claims = static::writerClaims('account:1', ['families']);
    }

    public function testSqlFilterCountsAndKindOrderAgreeWithFindFamily(): void
    {
        $expectedFamilyOfName = [];
        foreach (DriveFileFamilyTest::FAMILY_CASES as $caseIndex => [$contentType, $fileName, $expectedFamily]) {
            $name = sprintf('%02d %s', $caseIndex, $fileName);
            $this->createFileWithType($name, $contentType, 'case-' . $caseIndex);
            $expectedFamilyOfName[$name] = $expectedFamily;
        }
        $this->assertSame($expectedFamilyOfName, $this->findItemFamilyByName(), 'the list items carry findFamily()');

        $counts = array_column(static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/familyCounts', null, $this->claims))['items']), 'count', 'family');
        foreach (DriveFileFamily::FAMILIES as $family) {
            $expectedNames = array_keys(array_filter($expectedFamilyOfName, static fn(string $itemFamily): bool => $itemFamily === $family));
            $filteredNames = $this->listNames('families=' . $family);
            sort($expectedNames);
            sort($filteredNames);
            $this->assertSame($expectedNames, $filteredNames, "families={$family}: the SQL filter and findFamily() agree");
            $this->assertSame(count($expectedNames), $counts[$family], "C19 {$family}");
        }

        $familyRanks = array_flip(DriveFileFamily::FAMILIES);
        $rankedFamilies = array_map(static fn(string $name): int => $familyRanks[$expectedFamilyOfName[$name]], $this->listNames('orderBy=kind'));
        $sortedRanks = $rankedFamilies;
        sort($sortedRanks);
        $this->assertSame($sortedRanks, $rankedFamilies, 'the kind order ranks each file by its family');
    }

    public function testRenameChangesTheFamilyUnderTheStoredType(): void
    {
        $nodeId = $this->createFileWithType('x.html', 'text/html', 'renamed');
        $this->assertSame(['x.html' => DriveFileFamily::FAMILY_CODE], $this->findItemFamilyByName());
        $this->assertSame(['x.html'], $this->listNames('families=CODE'));

        $renamed = $this->callApi('POST', '/api/drive/nodes/' . $nodeId . '/move', ['name' => 'x.txt'], $this->claims, 'rename-x-txt');
        $this->assertSame(200, $renamed->getStatusCode(), (string)$renamed->getContent());
        $this->assertSame('text/html', EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "contentType" FROM "DriveNodes" WHERE "id" = ?', [$nodeId]), 'the rename keeps the stored type');
        $this->assertSame(['x.txt' => DriveFileFamily::FAMILY_TEXT], $this->findItemFamilyByName());
        $this->assertSame(['x.txt'], $this->listNames('families=TEXT'));
        $this->assertSame([], $this->listNames('families=CODE'));
    }

    /** A file uploaded under a plain name (operation keys take no spaces), renamed, with the content type of the case */
    protected function createFileWithType(string $name, string $contentType, string $keySuffix): int
    {
        $uploaded = $this->uploadFile($this->driveSpaceId, 'upload-' . $keySuffix . '.dat', 'content of ' . $keySuffix, $this->claims, [], 'family-' . $keySuffix);
        $nodeId = (int)$uploaded['driveNode']['id'];
        if ($name !== 'upload-' . $keySuffix . '.dat') {
            $renamed = $this->callApi('POST', '/api/drive/nodes/' . $nodeId . '/move', ['name' => $name], $this->claims, 'rename-' . $keySuffix);
            $this->assertSame(200, $renamed->getStatusCode(), (string)$renamed->getContent());
        }
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "contentType" = ? WHERE "id" = ?', [$contentType, $nodeId]);
        return $nodeId;
    }

    /** @return array<string, string> name => `family` of the list item, every file of the space */
    protected function findItemFamilyByName(): array
    {
        $response = $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?recursive=1&orderBy=created&limit=100', null, $this->claims);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $familyOfName = [];
        foreach (static::elements(static::json($response)['items']) as $item) {
            if (($item['nodeType'] ?? '') === 'FILE') {
                $familyOfName[$item['name']] = $item['family'];
            }
        }
        return $familyOfName;
    }

    /** @return string[] the file names of C1 (whole space) with `$query` */
    protected function listNames(string $query): array
    {
        $response = $this->callApi('GET', '/api/drive/spaces/' . $this->driveSpaceId . '/children?recursive=1&limit=100&' . $query, null, $this->claims);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        return array_column(static::elements(static::json($response)['driveNodes']), 'name');
    }
}
