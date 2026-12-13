<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Tests\CloudDriveServer\Support\ConcurrentDriveCall;
use DDD\Tests\CloudDriveServer\Support\MultiWorkerTestServer;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * Writes side by side into one folder, through a server with several worker processes (as php-fpm runs it): new files
 * (F5) and copies (F7), all into a folder the calls create by path. Every call succeeds, every file gets its own name,
 * the folder counts them all, and no call answers 500 (a deadlock between the writes was a 500 before).
 */
class ConcurrentWritesIntoOneFolderTest extends ServerApiTestCase
{
    public const int WORKER_COUNT = 8;

    public const int WRITES_PER_KIND = 8;

    public const string FOLDER_PATH = 'Set/Pictures';

    protected ?MultiWorkerTestServer $multiWorkerTestServer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->multiWorkerTestServer = new MultiWorkerTestServer(self::WORKER_COUNT);
        $this->multiWorkerTestServer->start();
    }

    protected function tearDown(): void
    {
        $this->multiWorkerTestServer?->stop();
        parent::tearDown();
    }

    public function testNewFilesAndCopiesWrittenSideBySideIntoOneFolderAllSucceedUnderTheirOwnNames(): void
    {
        $driveSpace = $this->createSpace('concurrent-writes', ['scope:concurrent']);
        $driveSpaceId = (int)$driveSpace['id'];
        $claims = static::writerClaims('account:1', ['scope:concurrent']);
        $sourceNode = $this->uploadFile($driveSpaceId, 'source.txt', 'the source of every copy', $claims);
        $sourceNodeId = (int)$sourceNode['driveNode']['id'];

        $concurrentDriveCalls = [];
        for ($writeNumber = 1; $writeNumber <= self::WRITES_PER_KIND; $writeNumber++) {
            $driveBlobId = $this->reserveUploadWithContent($driveSpaceId, 'new-' . $writeNumber . '.txt', 'new file ' . $writeNumber, $claims);
            $concurrentDriveCalls[] = new ConcurrentDriveCall('POST', '/api/drive/uploads/' . $driveBlobId . '/complete', [
                'name' => 'new-' . $writeNumber . '.txt',
                'folderPath' => self::FOLDER_PATH,
            ], $claims, 'concurrent-new-' . $writeNumber);
            $concurrentDriveCalls[] = new ConcurrentDriveCall('POST', '/api/drive/spaces/' . $driveSpaceId . '/copies', [
                'sourceDriveNodeId' => $sourceNodeId,
                'targetFolderPath' => self::FOLDER_PATH,
                'name' => 'copy-' . $writeNumber . '.txt',
            ], $claims, 'concurrent-copy-' . $writeNumber);
        }
        $this->multiWorkerTestServer->sendConcurrently($concurrentDriveCalls);

        $writtenNodeIds = [];
        foreach ($concurrentDriveCalls as $concurrentDriveCall) {
            $this->assertSame(200, $concurrentDriveCall->statusCode, $concurrentDriveCall->path . ' answered ' . $concurrentDriveCall->statusCode . ': ' . $concurrentDriveCall->responseBody . "\nserver log: " . $this->multiWorkerTestServer->readLogTail());
            $responseJson = $concurrentDriveCall->getResponseJson();
            $this->assertEmpty($responseJson['isConflict'] ?? null, $concurrentDriveCall->responseBody);
            $writtenNodeIds[] = (int)$responseJson['driveNode']['id'];
        }
        $this->assertCount(self::WRITES_PER_KIND * 2, array_unique($writtenNodeIds));

        $connection = EntityManagerFactory::getInstance()->getConnection();
        $nodeTableName = DBDriveNodeModel::getTableName();
        $folderRows = $connection->fetchAllAssociative('SELECT "id", "name", "childCount" FROM "' . $nodeTableName . '" WHERE "driveSpaceId" = ? AND "nodeType" = ? AND "trashedAt" IS NULL AND "name" IN (?, ?)', [$driveSpaceId, DriveNode::NODE_TYPE_FOLDER, 'Set', 'Pictures']);
        $this->assertCount(2, $folderRows, 'the folder path exists once');
        $picturesFolderRow = array_values(array_filter($folderRows, static fn(array $folderRow): bool => $folderRow['name'] === 'Pictures'))[0];
        $childNames = $connection->fetchFirstColumn('SELECT "name" FROM "' . $nodeTableName . '" WHERE "parentNodeId" = ? AND "trashedAt" IS NULL ORDER BY "name"', [(int)$picturesFolderRow['id']]);
        $expectedNames = [];
        for ($writeNumber = 1; $writeNumber <= self::WRITES_PER_KIND; $writeNumber++) {
            $expectedNames[] = 'copy-' . $writeNumber . '.txt';
            $expectedNames[] = 'new-' . $writeNumber . '.txt';
        }
        sort($expectedNames);
        $this->assertSame($expectedNames, $childNames);
        $this->assertSame(self::WRITES_PER_KIND * 2, (int)$picturesFolderRow['childCount']);
        $this->assertStringNotContainsString('Deadlock', $this->multiWorkerTestServer->readLogTail(200000));
    }

    /**
     * An upload reserved (F1) and its bytes sent (F3) in this process: the blob waiting for its completion
     *
     * @param array<string, mixed> $claims
     */
    protected function reserveUploadWithContent(int $driveSpaceId, string $name, string $content, array $claims): int
    {
        $reservation = $this->callApi('POST', '/api/drive/spaces/' . $driveSpaceId . '/uploads', [
            'sizeBytes' => strlen($content),
            'contentType' => 'text/plain',
            'fileName' => $name,
        ], $claims, 'reserve-' . $name);
        $this->assertSame(200, $reservation->getStatusCode(), (string)$reservation->getContent());
        $reservationData = static::json($reservation)['reservation'];
        if (!($reservationData['isContentKnown'] ?? false)) {
            $put = $this->callBytes('PUT', '/drive-content/uploads/content', $content, ['X-Drive-Token' => (string)$reservationData['uploadToken'], 'Content-Type' => 'application/octet-stream']);
            $this->assertSame(200, $put->getStatusCode(), (string)$put->getContent());
        }
        return (int)$reservationData['driveBlobId'];
    }
}
