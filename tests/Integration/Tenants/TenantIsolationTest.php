<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;

/**
 * The drive's isolation tests (docs: the plan's §7.1) on real tenant databases and buckets, one shared drive process.
 * Every test first shows its precondition: the other tenant's row, object or token exists and its owner reaches it.
 * The ids follow the plan: X-D1/X-D2 id guessing, X-D4 token replay with another credential, X-D7 the TRANSFER kind,
 * C-D1 the entity registry across a switch, C-D3 lock keys, C-D4 the settings overlay, E-D1 error texts, and the
 * buckets kept apart. ThreeTenantIsolationTest runs the same with three tenants.
 */
class TenantIsolationTest extends MultiTenantApiTestCase
{
    /** @var array<string, array<string, mixed>> the file node each tenant uploaded, by tenant id */
    protected array $fileNodesByTenant = [];

    protected function adjustTenantFile(TenantFileFixture $tenantFileFixture): void
    {
        // C-D4: only the first tenant keeps access events for 30 days
        $tenantFileFixture->entriesById[$this->getTenantIds()[0]]['settings'] = ['accessEventRetentionDays' => 30];
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->getTenantIds() as $tenantIndex => $tenantId) {
            $driveSpace = $this->createSpaceAs($tenantId, 'space-' . $tenantId);
            // the first tenant holds more nodes, so its ids reach beyond the others'
            for ($extraFile = 0; $extraFile < ($tenantIndex === 0 ? 4 : 0); $extraFile++) {
                $this->uploadFileAs($tenantId, (int)$driveSpace['id'], 'extra-' . $extraFile . '.txt', 'extra ' . $extraFile);
            }
            $this->fileNodesByTenant[$tenantId] = $this->uploadFileAs($tenantId, (int)$driveSpace['id'], 'secret-of-' . $tenantId . '.txt', 'content of ' . $tenantId)['driveNode'];
        }
    }

    /** Runs the queued ingests (multi-tenant: scans only in a consumer) so the files are released */
    protected function releaseUploadedFiles(): void
    {
        $consumer = $this->runConsumer('drive_ingest', 4 + count($this->getTenantIds()), 60);
        $this->assertSame(0, $consumer->getExitCode(), $consumer->getOutput() . $consumer->getErrorOutput());
    }

    public function testIdGuessingReadsOnlyTheOwnDatabase(): void
    {
        [$firstTenantId] = $this->getTenantIds();
        $firstNodeId = (int)$this->fileNodesByTenant[$firstTenantId]['id'];
        $this->assertSame(200, $this->callAs($firstTenantId, 'GET', '/api/drive/nodes/' . $firstNodeId, null, static::systemClaims())->getStatusCode(), 'precondition: its owner reads it');
        foreach (array_slice($this->getTenantIds(), 1) as $otherTenantId) {
            $this->assertGreaterThan((int)$this->fileNodesByTenant[$otherTenantId]['id'], $firstNodeId, 'precondition: the id exists only in the first tenant');
            $guess = $this->callAs($otherTenantId, 'GET', '/api/drive/nodes/' . $firstNodeId, null, static::systemClaims());
            $this->assertSame(404, $guess->getStatusCode(), $otherTenantId . ' guesses an id of another tenant');
            $ownNodeId = (int)$this->fileNodesByTenant[$otherTenantId]['id'];
            $own = static::json($this->callAs($otherTenantId, 'GET', '/api/drive/nodes/' . $ownNodeId, null, static::systemClaims()));
            $this->assertSame('secret-of-' . $otherTenantId . '.txt', $own['driveNode']['name'], 'the same id in its own database is its own node');
        }
    }

    public function testIdGuessingWritesNothingInAnotherDatabase(): void
    {
        [$firstTenantId, $otherTenantId] = $this->getTenantIds();
        $firstNodeId = (int)$this->fileNodesByTenant[$firstTenantId]['id'];
        foreach (['trash' => [], 'metadata' => ['description' => 'written by another tenant'], 'move' => ['name' => 'moved.txt']] as $action => $body) {
            $write = $this->callAs($otherTenantId, 'POST', '/api/drive/nodes/' . $firstNodeId . '/' . $action, $body, static::systemClaims(), 'guess-' . $action);
            $this->assertSame(404, $write->getStatusCode(), $action . ' on another tenant\'s id: ' . $write->getContent());
        }
        $row = $this->runInTenant($firstTenantId, static fn (): array|false => EntityManagerFactory::getInstance()->getConnection()->fetchAssociative(
            'SELECT "name", "trashedAt" FROM "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel::getTableName() . '" WHERE "id" = ?',
            [$firstNodeId]
        ));
        $this->assertSame('secret-of-' . $firstTenantId . '.txt', $row['name'] ?? null, 'the row in its own database is unchanged');
        $this->assertNull($row['trashedAt'] ?? null);
    }

    public function testADeliveryOfOneTenantIsRefusedWithAnotherTenantsCredential(): void
    {
        [$firstTenantId] = $this->getTenantIds();
        $this->releaseUploadedFiles();
        $deliveryResponse = $this->callAs($firstTenantId, 'POST', '/api/drive/deliveries', ['driveNodeId' => $this->fileNodesByTenant[$firstTenantId]['id']], static::systemClaims());
        $this->assertSame(200, $deliveryResponse->getStatusCode(), (string)$deliveryResponse->getContent());
        $url = (string)static::json($deliveryResponse)['url'];
        $this->assertSame('content of ' . $firstTenantId, static::body($this->callBytesAs($firstTenantId, 'GET', $url)), 'precondition: its owner reads the bytes');
        foreach (array_slice($this->getTenantIds(), 1) as $otherTenantId) {
            $replay = $this->callBytesAs($otherTenantId, 'GET', $url);
            $this->assertSame(403, $replay->getStatusCode(), $otherTenantId . ' replays the delivery: ' . $replay->getContent());
            $this->assertSame('TOKEN_INVALID', static::json($replay)['reasonCode'] ?? null, 'refused like a forged token');
            $this->assertStringNotContainsString('content of ' . $firstTenantId, static::body($replay));
        }
    }

    public function testATransferCredentialListsNothingAndMintsNoToken(): void
    {
        [$firstTenantId] = $this->getTenantIds();
        $transferCredential = $this->transferCredentialsById[$firstTenantId];
        $listingPath = '/api/drive/spaces/' . (int)$this->fileNodesByTenant[$firstTenantId]['driveSpaceId'] . '/children';
        $listing = $this->callAs($firstTenantId, 'GET', $listingPath, null, static::systemClaims(), null, [], $transferCredential);
        $this->assertSame(403, $listing->getStatusCode(), 'a TRANSFER credential lists no spaces');
        $minting = $this->callAs($firstTenantId, 'POST', '/api/drive/deliveries', ['driveNodeId' => $this->fileNodesByTenant[$firstTenantId]['id']], static::systemClaims(), null, [], $transferCredential);
        $this->assertSame(403, $minting->getStatusCode(), 'nor mints a delivery token');
        $normalListing = $this->callAs($firstTenantId, 'GET', $listingPath, null, static::systemClaims());
        $this->assertSame(200, $normalListing->getStatusCode(), 'precondition: the tenant\'s NORMAL credential does: ' . $normalListing->getContent());
    }

    public function testEachTenantsObjectsAreInItsOwnBucketOnly(): void
    {
        foreach ($this->getTenantIds() as $tenantId) {
            $storageKey = (string)$this->runInTenant($tenantId, fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
                'SELECT b."storageKey" FROM "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel::getTableName() . '" b WHERE b."sizeBytes" = ? ORDER BY b."id" DESC LIMIT 1',
                [strlen('content of ' . $tenantId)]
            ));
            $this->assertNotSame('', $storageKey);
            foreach ($this->getTenantIds() as $bucketTenantId) {
                $this->assertSame($bucketTenantId === $tenantId, static::hasObjectInBucket($bucketTenantId, $storageKey), sprintf('%s\'s object in the bucket of %s', $tenantId, $bucketTenantId));
            }
        }
    }

    public function testTheEntityRegistryNeverAnswersAnotherTenantsRow(): void
    {
        [$firstTenantId, $otherTenantId] = $this->getTenantIds();
        $firstNodeId = (int)$this->fileNodesByTenant[$firstTenantId]['id'];
        $loadNode = static function () use ($firstNodeId): ?DriveNode {
            /** @var DriveNodesService $driveNodesService */
            $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
            DDDService::instance()->deactivateEntityRightsRestrictions();
            try {
                $driveNode = $driveNodesService->find($firstNodeId, false);
                return $driveNode instanceof DriveNode ? $driveNode : null;
            } finally {
                DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
            }
        };
        $this->assertSame('secret-of-' . $firstTenantId . '.txt', $this->runInTenant($firstTenantId, $loadNode)?->name, 'precondition: loaded (and registered) in its own tenant');
        $this->assertNull($this->runInTenant($otherTenantId, $loadNode), 'the same id after the switch reads the other database, never the registered entity');
    }

    public function testLockAndCacheKeysOfTheSameIdDifferPerTenant(): void
    {
        $keys = [];
        foreach ($this->getTenantIds() as $tenantId) {
            $keys[$tenantId] = $this->runInTenant($tenantId, static fn (): string => DriveTenantContextService::instance()->buildCacheKey('clouddrive.ingest.version.42'));
        }
        $this->assertCount(count($this->getTenantIds()), array_unique($keys), 'each tenant has its own key for version 42');
        [$firstTenantId, $otherTenantId] = $this->getTenantIds();
        $lockToken = \DDD\Infrastructure\Cache\Cache::instance()->acquireLock($keys[$firstTenantId], 30);
        try {
            $otherLockToken = \DDD\Infrastructure\Cache\Cache::instance()->acquireLock($keys[$otherTenantId], 30);
            $this->assertNotNull($otherLockToken, 'the first tenant\'s lock never blocks the other\'s work on the same id');
            \DDD\Infrastructure\Cache\Cache::instance()->releaseLock($keys[$otherTenantId], (string)$otherLockToken);
        } finally {
            if ($lockToken !== null) {
                \DDD\Infrastructure\Cache\Cache::instance()->releaseLock($keys[$firstTenantId], $lockToken);
            }
        }
    }

    public function testTheSettingsOverlayFollowsEveryTenantSwitch(): void
    {
        [$firstTenantId, $otherTenantId] = $this->getTenantIds();
        $readRetention = static fn (): mixed => DriveServerSettings::get('settings.accessEventRetentionDays');
        $platformRetention = DriveServerSettings::get('settings.accessEventRetentionDays');
        $this->assertNotSame(30, $platformRetention, 'precondition: the platform keeps another number');
        foreach ([$firstTenantId, $otherTenantId, $firstTenantId, $otherTenantId] as $tenantId) {
            $this->assertSame($tenantId === $firstTenantId ? 30 : $platformRetention, $this->runInTenant($tenantId, $readRetention), $tenantId);
        }
    }

    public function testErrorsNameNothingOfAnotherTenant(): void
    {
        [$firstTenantId, $otherTenantId] = $this->getTenantIds();
        $firstNodeId = (int)$this->fileNodesByTenant[$firstTenantId]['id'];
        $forbiddenTexts = [$firstTenantId, static::getHostId($firstTenantId), static::getTenantBucket($firstTenantId), static::getTenantDatabaseName($firstTenantId), 'secret-of-' . $firstTenantId];
        $responses = [
            $this->callAs($otherTenantId, 'GET', '/api/drive/nodes/' . $firstNodeId, null, static::systemClaims()),
            $this->callAs($otherTenantId, 'POST', '/api/drive/spaces/999999/uploads', '{"broken', static::systemClaims(), 'broken-body'),
            $this->callAs($otherTenantId, 'POST', '/api/drive/uploads/' . $firstNodeId . '/complete', ['name' => 'x.txt'], static::systemClaims(), 'foreign-upload'),
            $this->callAs($otherTenantId, 'POST', '/api/drive/deliveries', ['driveNodeId' => $firstNodeId], static::systemClaims()),
            $this->callBytesAs($otherTenantId, 'PUT', '/drive-content/uploads/content', 'x', ['X-Drive-Token' => 'forged.token.value']),
        ];
        foreach ($responses as $response) {
            $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
            $text = (string)$response->getContent() . json_encode($response->headers->all());
            foreach ($forbiddenTexts as $forbiddenText) {
                $this->assertStringNotContainsString($forbiddenText, $text, 'an error names ' . $forbiddenText);
            }
        }
    }
}
