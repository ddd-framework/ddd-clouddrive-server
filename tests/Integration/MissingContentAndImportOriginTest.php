<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * A released file whose object is missing from the store (a restore, an object import still running) is answered
 * with 404 `CONTENT_OBJECT_MISSING` by D4 and F7, never as "too large" or as an internal error; an import names the
 * host's file source and provider, which the service does not know itself.
 */
class MissingContentAndImportOriginTest extends ServerApiTestCase
{
    public function testReadOfAFileWithoutItsObjectNamesTheMissingContent(): void
    {
        $space = $this->createSpace('agentSpace:13', ['agentDrive:account:1']);
        $claims = static::writerClaims('account:1', ['agentDrive:account:1']);
        $node = $this->uploadFile((int)$space['id'], 'deck.pptx', 'slides', $claims)['driveNode'];

        $tooLarge = $this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/bytes?maxBytes=3', null, $claims);
        $this->assertSame(404, $tooLarge->getStatusCode());
        $this->assertSame(DriveReasonCodes::CONTENT_TOO_LARGE, static::json($tooLarge)['reasonCode'] ?? null);
        $this->assertStringContainsString('6 bytes, more than the 3 bytes', (string)(static::json($tooLarge)['error'] ?? ''));

        $this->deleteObjectOfNode((int)$node['id']);
        $missing = $this->callApi('GET', '/api/drive/nodes/' . $node['id'] . '/bytes', null, $claims);
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame(DriveReasonCodes::CONTENT_OBJECT_MISSING, static::json($missing)['reasonCode'] ?? null);
        $error = (string)(static::json($missing)['error'] ?? '');
        $this->assertStringContainsString('missing from the drive\'s store', $error);
        $this->assertStringNotContainsString('larger', $error, 'a missing object is never reported as too large');
    }

    public function testCopyOfAFileWithoutItsObjectIsRefusedWithAReason(): void
    {
        $library = $this->createSpace('library', ['library']);
        $ownDrive = $this->createSpace('agentSpace:13', ['agentDrive:account:1']);
        $claims = static::writerClaims('account:1', ['library', 'agentDrive:account:1']);
        $node = $this->uploadFile((int)$library['id'], 'style.py', 'print(1)', $claims)['driveNode'];
        $this->deleteObjectOfNode((int)$node['id']);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $blobCountBefore = (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveBlobs"');
        $usedBytesBefore = (int)$connection->fetchOne('SELECT "usedBytes" FROM "DriveSpaces" WHERE "id" = ?', [(int)$ownDrive['id']]);

        $copy = $this->callApi('POST', '/api/drive/spaces/' . $ownDrive['id'] . '/copies', ['sourceDriveNodeId' => $node['id'], 'targetFolderPath' => 'brand'], $claims, 'copy-missing');

        $this->assertSame(404, $copy->getStatusCode(), (string)$copy->getContent());
        $this->assertSame(DriveReasonCodes::CONTENT_OBJECT_MISSING, static::json($copy)['reasonCode'] ?? null);
        $this->assertSame($blobCountBefore, (int)$connection->fetchOne('SELECT COUNT(*) FROM "DriveBlobs"'), 'no blob row is written');
        $this->assertSame($usedBytesBefore, (int)$connection->fetchOne('SELECT "usedBytes" FROM "DriveSpaces" WHERE "id" = ?', [(int)$ownDrive['id']]), 'no quota is reserved');
    }

    public function testImportKeepsTheHostsFileSourceAndProvider(): void
    {
        $space = $this->createSpace('agentSpace:13', ['agentDrive:account:1']);
        $claims = static::writerClaims('account:1', ['agentDrive:account:1']);
        $fromMediaLibrary = $this->uploadFile((int)$space['id'], 'partner-logo-1319.png', 'logo', $claims, [
            'comment' => 'imported from the media library',
            'fileWrite' => ['origin' => 'IMPORT', 'importSourceName' => 'media', 'importSourceReference' => '1319', 'isContentUntrusted' => true],
            'scanWaitSeconds' => 20,
        ], 'media')['driveNode'];
        $fromConnectedDrive = $this->uploadFile((int)$space['id'], 'brief.pdf', 'brief', $claims, [
            'fileWrite' => ['origin' => 'IMPORT', 'importSourceName' => 'external', 'importSourceReference' => '77', 'importAgentConnectionId' => 5, 'importProvider' => 'GOOGLE'],
        ], 'external')['driveNode'];

        $connection = EntityManagerFactory::getInstance()->getConnection();
        $this->assertSame(
            ['media', '1319', null],
            array_values($connection->fetchNumeric('SELECT "importSourceName", "importSourceReference", "importProvider" FROM "DriveFileVersions" WHERE "driveNodeId" = ?', [(int)$fromMediaLibrary['id']]) ?: [])
        );
        $this->assertSame(
            ['external', 'GOOGLE'],
            array_values($connection->fetchNumeric('SELECT "importSourceName", "importProvider" FROM "DriveFileVersions" WHERE "driveNodeId" = ?', [(int)$fromConnectedDrive['id']]) ?: [])
        );

        $badName = $this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'bad.txt'], $claims, 'bad-reserve');
        $reservation = static::json($badName)['reservation'];
        if (!($reservation['isContentKnown'] ?? false)) {
            $this->callBytes('PUT', '/drive-content/uploads/content', 'bad', ['X-Drive-Token' => (string)$reservation['uploadToken'], 'Content-Type' => 'application/octet-stream']);
        }
        $refused = $this->callApi('POST', '/api/drive/uploads/' . $reservation['driveBlobId'] . '/complete', ['name' => 'bad.txt', 'fileWrite' => ['origin' => 'IMPORT', 'importSourceName' => 'media library']], $claims, 'bad-complete');
        $this->assertSame(400, $refused->getStatusCode(), 'a malformed source name is still refused');
    }

    protected function deleteObjectOfNode(int $driveNodeId): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $storageKey = (string)$connection->fetchOne('SELECT b."storageKey" FROM "DriveBlobs" b JOIN "DriveFileVersions" v ON v."driveBlobId" = b."id" WHERE v."driveNodeId" = ?', [$driveNodeId]);
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        $driveBlobsService->getObjectStorage()->deleteObject($storageKey);
        $this->assertNull($driveBlobsService->getObjectStorage()->headObject($storageKey));
    }
}
