<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealing;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealingState;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Integration\Search\ContentSearchTest;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;

/**
 * The content index's healing sweep in multi-tenant mode (Qdrant, `DDD_CLOUDDRIVE_SERVER_TEST_QDRANT_URL`): each
 * tenant's cursor moves over its own files run after run, whatever the other tenant's sweep does in between, and each
 * tenant's state stays in its own store.
 */
class TenantIndexHealingSweepTest extends MultiTenantApiTestCase
{
    /** The sweep's files per run with `heal.sweepRatePerMinute` 1 */
    public const int SWEEP_FILES_PER_RUN = 15;

    protected string $collectionPrefix = '';

    protected function setUp(): void
    {
        parent::setUp();
        $qdrantUrl = (string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME);
        if ($qdrantUrl === '' || @file_get_contents(rtrim($qdrantUrl, '/') . '/collections') === false) {
            $this->markTestSkipped('Needs a Qdrant (' . ContentSearchTest::QDRANT_URL_TEST_ENV_NAME . ').');
        }
        $this->collectionPrefix = 'test' . bin2hex(random_bytes(4));
        putenv(DriveContentIndexSettings::QDRANT_URL_ENV_NAME . '=' . $qdrantUrl);
        $_ENV[DriveContentIndexSettings::QDRANT_URL_ENV_NAME] = $qdrantUrl;
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.enabled', true);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.engine', DriveContentIndexSettings::ENGINE_QDRANT);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.collectionPrefix', $this->collectionPrefix);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.adapter', DriveContentIndexSettings::EMBEDDER_FAKE);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.dimensions', 64);
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.sweepRatePerMinute', 1);
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.vectorsRatePerMinute', 0);
        foreach ($this->getTenantIds() as $tenantId) {
            $this->runInTenant($tenantId, fn () => $this->getContentIndexService()->provisionTenant());
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->collectionPrefix !== '' && isset($this->tenantFileFixture)) {
                foreach ($this->getTenantIds() as $tenantId) {
                    $this->runInTenant($tenantId, fn () => $this->getContentIndexService()->dropTenant());
                }
            }
        } finally {
            Config::resetSettingOverridesForTest();
            putenv(DriveContentIndexSettings::QDRANT_URL_ENV_NAME);
            unset($_ENV[DriveContentIndexSettings::QDRANT_URL_ENV_NAME]);
            parent::tearDown();
        }
    }

    public function testEachTenantsSweepCursorMovesOverItsOwnFiles(): void
    {
        $fileIdsByTenantId = [];
        foreach (['tenant-a' => 40, 'tenant-b' => 3] as $tenantId => $copyCount) {
            $driveSpace = $this->createSpaceAs($tenantId, 'sweep-' . $tenantId);
            $templateNodeId = (int)$this->uploadFileAs($tenantId, (int)$driveSpace['id'], 'template.txt', 'the template of ' . $tenantId)['driveNode']['id'];
            $fileIdsByTenantId[$tenantId] = [$templateNodeId, ...$this->runInTenant($tenantId, fn (): array => $this->copyFileNodeRows($templateNodeId, $copyCount))];
        }
        $tenantAFileIds = $fileIdsByTenantId['tenant-a'];

        // as `app:drive:maintain --all-tenants`: one tenant after the other, run after run
        $expectedCursors = [$tenantAFileIds[14], $tenantAFileIds[29], 0];
        foreach ($expectedCursors as $runNumber => $expectedCursor) {
            $tenantAHealing = $this->runHealingInTenant('tenant-a');
            $tenantBHealing = $this->runHealingInTenant('tenant-b');
            $tenantAState = $this->findHealingStateInTenant('tenant-a');
            $this->assertSame($expectedCursor, $tenantAState->sweepAfterNodeId, 'tenant-a after run ' . ($runNumber + 1));
            $this->assertSame($runNumber === 0 ? 0 : $tenantAFileIds[15 * $runNumber - 1], $tenantAHealing->sweepFromNodeId);
            $this->assertTrue($tenantBHealing->isSweepPassCompleted, 'tenant-b has fewer files than a run');
            $this->assertSame(0, $this->findHealingStateInTenant('tenant-b')->sweepAfterNodeId);
        }
        $this->assertTrue($tenantAHealing->isSweepPassCompleted);
        $this->assertSame(end($tenantAFileIds), $tenantAHealing->sweepToNodeId);
        $this->assertNotNull($this->findHealingStateInTenant('tenant-a')->lastSweepPassCompletedAt);
    }

    protected function runHealingInTenant(string $tenantId): DriveIndexHealing
    {
        return $this->runInTenant($tenantId, function (): DriveIndexHealing {
            /** @var DriveIndexHealingService $driveIndexHealingService */
            $driveIndexHealingService = DDDService::instance()->getService(DriveIndexHealingService::class);
            return DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('maintain'), $driveIndexHealingService->runHealing(...), false);
        });
    }

    protected function findHealingStateInTenant(string $tenantId): DriveIndexHealingState
    {
        return $this->runInTenant($tenantId, function (): DriveIndexHealingState {
            /** @var DriveIndexHealingService $driveIndexHealingService */
            $driveIndexHealingService = DDDService::instance()->getService(DriveIndexHealingService::class);
            return $driveIndexHealingService->findHealingState();
        });
    }

    /**
     * Copies the row of a file node `$count` times under new names in the active tenant's database: many files without
     * uploading them; the new ids in order
     *
     * @return int[]
     */
    protected function copyFileNodeRows(int $driveNodeId, int $count): array
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $columnNames = $connection->fetchFirstColumn(
            'SELECT "column_name" FROM "information_schema"."columns" WHERE "table_schema" = current_schema() AND "table_name" = ? AND "column_name" NOT IN (?, ?, ?, ?) AND "is_generated" = ? ORDER BY "ordinal_position"',
            ['DriveNodes', 'id', 'name', 'nameSlot', 'nameFolded', 'NEVER']
        );
        $columnList = implode(', ', array_map(static fn (string $columnName): string => '"' . $columnName . '"', $columnNames));
        $copiedNodeIds = [];
        for ($copyNumber = 1; $copyNumber <= $count; $copyNumber++) {
            $copyName = 'copy-' . $copyNumber . '.txt';
            $copiedNodeIds[] = (int)$connection->fetchOne(
                'INSERT INTO "DriveNodes" (' . $columnList . ', "name", "nameSlot", "nameFolded") SELECT ' . $columnList . ', ?, ?, ? FROM "DriveNodes" WHERE "id" = ? RETURNING "id"',
                [$copyName, $copyName, $copyName, $driveNodeId]
            );
        }
        return $copiedNodeIds;
    }

    protected function getContentIndexService(): DriveContentIndexService
    {
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        return $driveContentIndexService;
    }
}
