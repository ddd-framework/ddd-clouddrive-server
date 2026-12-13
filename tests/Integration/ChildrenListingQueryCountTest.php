<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Tests\CloudDriveServer\Support\CountingSqlLogger;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * The children list of a folder of pictures (C1, the drive grid's first call) costs a fixed number of SQL statements,
 * whatever the number of items: the versions, blobs, derivatives, staged changes, origins and creators of a page are
 * read once for the page, never once per item.
 */
class ChildrenListingQueryCountTest extends ServerApiTestCase
{
    public function testAPageOfSixtyPicturesCostsAsManyStatementsAsAPageOfTwo(): void
    {
        $space = $this->createSpace('children-count', ['children-count']);
        $claims = static::writerClaims('account:1', ['children-count']);
        $folderNode = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Pictures'], $claims, 'folder-pictures'))['driveNode'];
        $smallFolderNode = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/folders', ['name' => 'Two'], $claims, 'folder-two'))['driveNode'];
        for ($pictureNumber = 1; $pictureNumber <= 60; $pictureNumber++) {
            $this->uploadFile((int)$space['id'], 'photo-' . $pictureNumber . '.png', DrivePictureFixtures::buildPng(64 + $pictureNumber, 48), $claims, ['folderNodeId' => $folderNode['id']], 'p' . $pictureNumber);
            if ($pictureNumber <= 2) {
                $this->uploadFile((int)$space['id'], 'small-' . $pictureNumber . '.png', DrivePictureFixtures::buildPng(64, 48 + $pictureNumber), $claims, ['folderNodeId' => $smallFolderNode['id']], 's' . $pictureNumber);
            }
        }
        static::markEveryDerivativeReady();

        $largePage = $this->listChildrenCountingStatements((int)$space['id'], (int)$folderNode['id'], $claims);
        $smallPage = $this->listChildrenCountingStatements((int)$space['id'], (int)$smallFolderNode['id'], $claims);
        $this->assertCount(60, $largePage['items']);
        $this->assertCount(2, $smallPage['items']);
        foreach ($largePage['items'] as $item) {
            $this->assertSame('READY', $item['previewState'] ?? null, (string)json_encode($item));
        }
        $this->assertSame($smallPage['statementCount'], $largePage['statementCount'], "a page of 60 pictures costs more statements than a page of 2:\n" . implode("\n", $largePage['statements']));
    }

    /**
     * @param array<string, mixed> $claims
     * @return array{items: array<int, array<string, mixed>>, statementCount: int, statements: string[]} (test helper)
     */
    protected function listChildrenCountingStatements(int $driveSpaceId, int $folderNodeId, array $claims): array
    {
        $countingSqlLogger = (new CountingSqlLogger())->attachTo(EntityManagerFactory::getInstance()->getConnection());
        $startedAt = hrtime(true);
        try {
            $response = $this->callApi('GET', '/api/drive/spaces/' . $driveSpaceId . '/children?folderNodeId=' . $folderNodeId . '&limit=100', null, $claims);
        } finally {
            $countingSqlLogger->detach();
        }
        $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        if (getenv('DDD_CLOUDDRIVE_SERVER_TEST_TRACE') === '1') {
            fwrite(STDERR, sprintf("\nchildren of %d: %.1f ms, %d statements (%d reads)\n", $folderNodeId, $elapsedMilliseconds, count($countingSqlLogger->statements), $countingSqlLogger->countReadStatements()));
            $statementCounts = array_count_values(array_map(static fn(string $statement): string => substr((string)preg_replace('/^SELECT .*? FROM /', 'FROM ', (string)preg_replace('/\s+/', ' ', $statement)), 0, 400), $countingSqlLogger->statements));
            arsort($statementCounts);
            foreach ($statementCounts as $statement => $count) {
                fwrite(STDERR, $count . 'x ' . $statement . "\n");
            }
        }
        return [
            'items' => static::elements(static::json($response)['items'] ?? null),
            'statementCount' => $countingSqlLogger->countReadStatements(),
            'statements' => $countingSqlLogger->statements,
        ];
    }

    /** Every derivative row READY (the list reads the rows only; making the pictures is not what this test measures) */
    protected static function markEveryDerivativeReady(): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "state" = ?, "storageKey" = \'derivatives/\' || "id", "width" = 320, "height" = 240',
            [DriveBlobDerivative::STATE_READY]
        );
    }
}
