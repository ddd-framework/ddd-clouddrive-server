<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistry;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Domain\CloudDrive\Services\Server\DriveMalwareScannersService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTransfersService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveReleaseHeaderSubscriber;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantQueueSelector;
use DDD\Presentation\Base\Controller\HttpController;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * L4: the monitoring's scrape in the Prometheus text format, with the service credential only (no call context; a
 * READ_ONLY credential is enough). Gauges: the waiting messages per queue (every queue of the service, `drive_failed`
 * included, empty ones as 0), the age of the oldest message ready for a consumer per queue (0 when none), the scanner
 * (reachable, signature age, a problem), transfers prepared longer than `preparedTransferWarningMinutes`, the release
 * (docs/operations.md › Monitoring). Multi-tenant: a tenant credential gets these gauges of its own database only; the
 * platform credential gets the platform view ({@see buildPlatformLines()}).
 */
class DriveMetricsController extends HttpController
{
    public const string CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

    #[Get('/metrics')]
    #[Summary('DriveService Metrics')]
    #[DriveRoute(withoutContext: true, platformCredential: true)]
    public function getDriveMetrics(
        DriveMalwareScannersService $driveMalwareScannersService,
        DriveOfficeRenditionsService $driveOfficeRenditionsService,
        DriveTransfersService $driveTransfersService
    ): Response {
        $driveTenantContextService = DriveTenantContextService::instance();
        if ($driveTenantContextService->isMultiTenantMode() && $driveTenantContextService->getActiveTenant() === null) {
            return static::buildResponse(static::buildPlatformLines($driveMalwareScannersService));
        }
        $status = DriveServiceStatusController::collectStatus($driveMalwareScannersService, $driveOfficeRenditionsService, $driveTransfersService);
        $lines = [];
        static::addGauge($lines, 'drive_up', 'The service answers and reaches its database.', [[[], 1]]);
        static::addGauge($lines, 'drive_release_info', 'The release of the running image (label release).', [[['release' => DriveReleaseHeaderSubscriber::getRelease()], 1]]);
        $samples = [];
        foreach (static::countWaitingMessagesPerQueue() as $queueName => $waitingMessages) {
            $samples[] = [['queue_name' => $queueName], $waitingMessages];
        }
        static::addGauge($lines, 'drive_messenger_messages', 'Messages waiting in the queue (messenger_messages, not delivered).', $samples);
        $samples = [];
        foreach (static::findOldestReadyMessageAgeSecondsPerQueue() as $queueName => $oldestReadyMessageAgeSeconds) {
            $samples[] = [['queue_name' => $queueName], $oldestReadyMessageAgeSeconds];
        }
        static::addGauge($lines, 'drive_queue_oldest_age_seconds', 'Seconds since the oldest message ready for a consumer became available (not delivered, available_at reached; 0 when none).', $samples);
        static::addGauge($lines, 'drive_scanner_up', 'The configured malware scanner answers.', [[[], $status->isScannerReachable ? 1 : 0]]);
        if ($status->signatureAgeHours !== null) {
            static::addGauge($lines, 'drive_scanner_signature_age_hours', 'Hours since the scanner signature date.', [[[], $status->signatureAgeHours]]);
        }
        static::addGauge($lines, 'drive_scanner_problem', 'The scanner refuses or is missing (the reason is in L1).', [[[], $status->scannerProblem !== null ? 1 : 0]]);
        static::addGauge($lines, 'drive_transfers_stale', 'Transfers prepared longer than preparedTransferWarningMinutes.', [[[], count($status->staleTransferIds)]]);
        static::addGauge($lines, 'drive_ocr_problem', 'OCR is on but cannot read: tools or sandbox missing (the reason is in L1).', [[[], $status->ocrProblem !== null ? 1 : 0]]);
        static::addGauge($lines, 'drive_renditions_problem', 'Office renditions are enabled but not routed to a worker, or their converter sandbox cannot run (the reason is in L1).', [[[], $status->renditionRoutingProblem !== null || $status->converterSandboxProblem !== null ? 1 : 0]]);
        return static::buildResponse([...$lines, ...static::buildContentIndexHealingLines()]);
    }

    /**
     * What the content index's self-healing still owes (docs/operations.md › Content index › Self-healing), only while
     * the tenant's content index is on: the FAILED tasks by reason code (`final` 1: the maintenance no longer retries
     * them), the points without a meaning vector the maintenance last counted, when its sweep last ran and last went
     * through every file. Read from the tenant's database and store (no search service call); a part that cannot be
     * read gives no sample.
     *
     * @return string[]
     */
    public static function buildContentIndexHealingLines(): array
    {
        $lines = [];
        try {
            /** @var DriveContentIndexService $driveContentIndexService */
            $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
            if (!$driveContentIndexService->getSettings()->isActive()) {
                return [];
            }
        } catch (Throwable) {
            return [];
        }
        $failedSamples = [];
        try {
            /** @var DriveIndexTasksService $driveIndexTasksService */
            $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
            if ($driveIndexTasksService->isTaskTablePresent()) {
                foreach ($driveIndexTasksService->countFailedTasksByReason()->getElements() as $driveIndexTaskFailureCount) {
                    $failedSamples[] = [['reason_code' => $driveIndexTaskFailureCount->reasonCode, 'final' => $driveIndexTaskFailureCount->isFinal ? '1' : '0'], $driveIndexTaskFailureCount->taskCount];
                }
            }
        } catch (Throwable) {
            $failedSamples = [];
        }
        static::addGauge($lines, 'drive_index_tasks_failed', 'FAILED content index tasks by reason code; final="0": a cause outside the file, the maintenance retries them after heal.retryPauseHours.', $failedSamples);
        try {
            /** @var DriveIndexHealingService $driveIndexHealingService */
            $driveIndexHealingService = DDDService::instance()->getService(DriveIndexHealingService::class);
            $driveIndexHealingState = $driveIndexHealingService->findHealingState();
        } catch (Throwable) {
            return $lines;
        }
        if ($driveIndexHealingState->pointsWithoutVector !== null) {
            static::addGauge($lines, 'drive_index_points_without_vector', 'Index points without a meaning vector at the maintenance\'s last count (passages left without one on purpose not counted); the maintenance queues their files.', [[[], $driveIndexHealingState->pointsWithoutVector]]);
        }
        if ($driveIndexHealingState->lastSweepAt !== null) {
            static::addGauge($lines, 'drive_index_heal_last_sweep_timestamp_seconds', 'When the maintenance\'s sweep over the files for missing index points and texts last ran (Unix seconds).', [[[], $driveIndexHealingState->lastSweepAt]]);
        }
        // 0 after a run that did its work; per stop reason while runs stop (alert: > 2, the search service not reachable)
        static::addGauge($lines, 'drive_index_heal_stopped_runs', 'Runs in a row of the maintenance\'s self-healing that stopped before their work, by reason (ENGINE_UNAVAILABLE: the search service did not answer, e.g. a NetworkPolicy without it); 0 after a run that did its work.', [[
            $driveIndexHealingState->lastStoppedReason !== null ? ['reason' => $driveIndexHealingState->lastStoppedReason] : [],
            $driveIndexHealingState->stoppedRunCount,
        ]]);
        if ($driveIndexHealingState->lastSweepPassCompletedAt !== null) {
            static::addGauge($lines, 'drive_index_heal_last_pass_completed_timestamp_seconds', 'When the sweep last went through every file (Unix seconds).', [[[], $driveIndexHealingState->lastSweepPassCompletedAt]]);
        }
        return $lines;
    }

    /** @param string[] $lines */
    protected static function buildResponse(array $lines): Response
    {
        return new Response(implode("\n", $lines) . "\n", Response::HTTP_OK, ['Content-Type' => self::CONTENT_TYPE, 'Cache-Control' => 'no-store']);
    }

    /**
     * Multi-tenant, the platform credential: the platform view. Per tenant (label `tenant`) only what the platform
     * holds itself — the breaker and the queue facts of the control store — never a number read from a tenant's
     * database; the registry (served and skipped entries). The shared clamd is not asked from a web pod (its ingress is
     * the ingest consumers'): monitor it with its own exporter. A tenant credential gets the tenant view
     * instead (the gauges above, read inside its own database, without any tenant label).
     *
     * @return string[]
     */
    public static function buildPlatformLines(DriveMalwareScannersService $driveMalwareScannersService): array
    {
        $driveTenantRegistry = DriveTenantContextService::instance()->getRegistry();
        $lines = [];
        static::addGauge($lines, 'drive_up', 'The service answers (platform view: no tenant database is asked).', [[[], 1]]);
        static::addGauge($lines, 'drive_release_info', 'The release of the running image (label release).', [[['release' => DriveReleaseHeaderSubscriber::getRelease()], 1]]);
        static::addGauge($lines, 'drive_tenants_served', 'Tenants the registry serves.', [[[], count($driveTenantRegistry->tenants->getIds())]]);
        static::addGauge($lines, 'drive_tenants_skipped', 'Entries of the tenant file that are not served (a WARNING "tenant entry <id> skipped: <reason>" per entry, once per pod).', [[[], count($driveTenantRegistry->skippedEntries->getElements())]]);
        static::addGauge($lines, 'drive_tenant_registry_error', 'The tenant file could not be read (the last good registry is served).', [[[], $driveTenantRegistry->loadError !== null ? 1 : 0]]);
        /** @var DriveTenantBreakerService $driveTenantBreakerService */
        $driveTenantBreakerService = DDDService::instance()->getService(DriveTenantBreakerService::class);
        try {
            $openTenantIds = $driveTenantBreakerService->findOpenTenantIds();
        } catch (Throwable) {
            // the store cannot be read: every breaker counts as open (its consumers admit nothing either)
            $openTenantIds = $driveTenantRegistry->tenants->getIds();
        }
        $breakerSamples = [];
        foreach ($driveTenantRegistry->tenants->getIds() as $tenantId) {
            $breakerSamples[] = [['tenant' => $tenantId], in_array($tenantId, $openTenantIds, true) ? 1 : 0];
        }
        static::addGauge($lines, 'drive_tenant_breaker_open', 'The breaker of the tenant is open (its requests and jobs answer TENANT_UNAVAILABLE).', $breakerSamples);
        static::addGauge($lines, 'drive_tenant_up', 'The tenant is served: its entry is valid and its breaker closed (0: skipped entry or open breaker).', static::buildTenantUpSamples($driveTenantRegistry, $openTenantIds));
        $runningSamples = [];
        $dueSamples = [];
        $pausedSamples = [];
        try {
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            $now = time();
            foreach (DriveDoctrineTransportFactory::QUEUE_NAMES as $queueName) {
                $driveTenantQueueStates = $driveControlStoreService->findTenantQueueStates($queueName);
                $pausedTenantIds = $queueName === DriveDoctrineTransportFactory::FAILED_QUEUE_NAME ? [] : $driveControlStoreService->findPausedTenantIdsOfQueue($queueName);
                foreach ($driveTenantRegistry->tenants->getIds() as $tenantId) {
                    if ($queueName !== DriveDoctrineTransportFactory::FAILED_QUEUE_NAME) {
                        $pausedSamples[] = [['tenant' => $tenantId, 'queue_name' => $queueName], in_array($tenantId, $pausedTenantIds, true) ? 1 : 0];
                    }
                    $driveTenantQueueState = $driveTenantQueueStates->findStateOfTenant($tenantId);
                    $runningSamples[] = [['tenant' => $tenantId, 'queue_name' => $queueName], $driveTenantQueueState->runningCount];
                    $dueSamples[] = [['tenant' => $tenantId, 'queue_name' => $queueName], $driveTenantQueueState->hasHint && $driveTenantQueueState->mayHaveDueWork($now) ? 1 : 0];
                }
            }
        } catch (Throwable) {
            // the control store is not reachable or has no tenant tables yet: no queue facts
            $runningSamples = $dueSamples = $pausedSamples = [];
        }
        $liveSamples = [];
        $deficitSamples = [];
        try {
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            $heartbeatFreshSeconds = DriveQueueSettings::fromConfig()->heartbeatStaleSeconds;
            foreach (DriveTenantQueueSelector::getQueueNamesWithShares($driveTenantRegistry) as $queueName) {
                // measured (fresh supervisor heartbeats); an unreadable store gives no sample rather than a zero
                $liveConsumerCount = $driveControlStoreService->measureLiveConsumers($queueName, $heartbeatFreshSeconds);
                $liveSamples[] = [['queue_name' => $queueName], $liveConsumerCount];
                $deficitSamples[] = [['queue_name' => $queueName], DriveTenantQueueSelector::findReservationDeficit($driveTenantRegistry, $queueName, $liveConsumerCount)];
            }
        } catch (Throwable) {
            $liveSamples = $deficitSamples = [];
        }
        static::addGauge($lines, 'drive_consumers_live', 'Consumers of the queue with a fresh supervisor heartbeat (control store).', $liveSamples);
        static::addGauge($lines, 'drive_consumers_reservation_deficit', 'Consumers missing for the reserved shares of the queue: max(0, sum of reserved + 1 - live). Above 0 the bounds of the reserved shares do not hold.', $deficitSamples);
        static::addGauge($lines, 'drive_tenant_jobs_running', 'Jobs of the tenant under a lease (control store).', $runningSamples);
        static::addGauge($lines, 'drive_tenant_queue_due', 'The control store knows due work of the tenant in the queue.', $dueSamples);
        $bookkeepingSamples = [];
        try {
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            foreach ($driveControlStoreService->findBookkeepingFailureCounts()->getElements() as $driveTenantBookkeepingFailureCount) {
                $bookkeepingSamples[] = [['tenant' => $driveTenantBookkeepingFailureCount->tenantId, 'operation' => $driveTenantBookkeepingFailureCount->operation], $driveTenantBookkeepingFailureCount->failureCount];
            }
        } catch (Throwable) {
            $bookkeepingSamples = [];
        }
        static::addCounter($lines, 'drive_tenant_bookkeeping_failures_total', 'Failed bookkeeping steps of the tenant\'s queue (operation hint_empty, hint_work: a hint not written; the jobs wait for the prober).', $bookkeepingSamples);
        static::addGauge($lines, 'drive_queue_paused', 'The tenant is paused on the queue (quarantine after repeated job deaths; logged when it starts).', $pausedSamples);
        return $lines;
    }

    /**
     * The waiting messages of every queue of the service and of any other queue found in the table
     *
     * @return array<string, int>
     */
    public static function countWaitingMessagesPerQueue(): array
    {
        $waitingMessagesPerQueue = array_fill_keys(DriveDoctrineTransportFactory::QUEUE_NAMES, 0);
        try {
            $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllKeyValue(
                'SELECT queue_name, COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE delivered_at IS NULL GROUP BY queue_name'
            );
        } catch (Throwable) {
            // the table is created by app:drive:schema:apply; before that every queue is empty
            $rows = [];
        }
        foreach ($rows as $queueName => $waitingMessages) {
            $waitingMessagesPerQueue[(string)$queueName] = (int)$waitingMessages;
        }
        return $waitingMessagesPerQueue;
    }

    /**
     * Per queue (the same queues as {@see countWaitingMessagesPerQueue()}), the seconds since the oldest message that a
     * consumer could take now became available: not delivered (`delivered_at IS NULL`, so no message under a lease) and
     * `available_at` reached (a message delayed into the future, a retry waiting for its backoff, is not counted).
     * The age counts from `available_at`: for a message sent without delay its creation, for a retried one the end of
     * its backoff, for one moved to `drive_failed` the move. 0 for a queue without such a message, and for every queue
     * before the table exists (as the count). One grouped query over `messenger_messages`; the age is computed in PHP
     * against the same UTC clock the transport writes `available_at` with.
     *
     * @return array<string, int>
     */
    public static function findOldestReadyMessageAgeSecondsPerQueue(?DateTimeImmutable $now = null): array
    {
        $utcTimeZone = new DateTimeZone('UTC');
        $now = ($now ?? new DateTimeImmutable('now', $utcTimeZone))->setTimezone($utcTimeZone);
        $oldestReadyMessageAgeSecondsPerQueue = array_fill_keys(DriveDoctrineTransportFactory::QUEUE_NAMES, 0);
        try {
            $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllKeyValue(
                'SELECT queue_name, MIN(available_at) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME
                . ' WHERE delivered_at IS NULL AND available_at <= ? GROUP BY queue_name',
                [$now],
                [Types::DATETIME_IMMUTABLE]
            );
        } catch (Throwable) {
            // the table is created by app:drive:schema:apply; before that every queue is empty
            $rows = [];
        }
        foreach ($rows as $queueName => $oldestAvailableAt) {
            if (!is_string($oldestAvailableAt) || $oldestAvailableAt === '') {
                continue;
            }
            try {
                $oldestAvailableAtTime = new DateTimeImmutable($oldestAvailableAt, $utcTimeZone);
            } catch (Throwable) {
                continue;
            }
            $oldestReadyMessageAgeSecondsPerQueue[(string)$queueName] = max(0, $now->getTimestamp() - $oldestAvailableAtTime->getTimestamp());
        }
        return $oldestReadyMessageAgeSecondsPerQueue;
    }

    /**
     * The samples of `drive_tenant_up`: one per tenant. A served tenant (also one serving its retained generation while
     * its new entry is skipped) is up unless its breaker is open; an entry the registry does not serve at all is down.
     *
     * @param string[] $openTenantIds
     * @return array<int, array{0: array<string, string>, 1: int}> labels and value
     */
    protected static function buildTenantUpSamples(DriveTenantRegistry $driveTenantRegistry, array $openTenantIds): array
    {
        $upSamples = [];
        $servedTenantIds = $driveTenantRegistry->tenants->getIds();
        foreach ($servedTenantIds as $tenantId) {
            $upSamples[] = [['tenant' => $tenantId], in_array($tenantId, $openTenantIds, true) ? 0 : 1];
        }
        foreach ($driveTenantRegistry->skippedEntries->getElements() as $driveTenantSkippedEntry) {
            $skippedTenantId = (string)$driveTenantSkippedEntry->tenantIdOrIndex;
            // an entry the file names but the registry does not serve (invalid, secrets pending): down; one that
            // still serves its retained generation is listed once, above
            if (preg_match(DriveTenant::ID_PATTERN, $skippedTenantId) === 1 && !in_array($skippedTenantId, $servedTenantIds, true)) {
                $upSamples[] = [['tenant' => $skippedTenantId], 0];
            }
        }
        return $upSamples;
    }

    /**
     * @param string[] $lines
     * @param array<int, array{0: array<string, string>, 1: int|float}> $samples labels and value
     */
    protected static function addGauge(array &$lines, string $metricName, string $help, array $samples): void
    {
        static::addMetric($lines, $metricName, 'gauge', $help, $samples);
    }

    /**
     * @param string[] $lines
     * @param array<int, array{0: array<string, string>, 1: int|float}> $samples labels and value
     */
    protected static function addCounter(array &$lines, string $metricName, string $help, array $samples): void
    {
        static::addMetric($lines, $metricName, 'counter', $help, $samples);
    }

    /**
     * @param string[] $lines
     * @param array<int, array{0: array<string, string>, 1: int|float}> $samples labels and value
     */
    protected static function addMetric(array &$lines, string $metricName, string $metricType, string $help, array $samples): void
    {
        $lines[] = '# HELP ' . $metricName . ' ' . $help;
        $lines[] = '# TYPE ' . $metricName . ' ' . $metricType;
        foreach ($samples as [$labels, $value]) {
            $labelParts = [];
            foreach ($labels as $labelName => $labelValue) {
                $labelParts[] = $labelName . '="' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $labelValue) . '"';
            }
            $lines[] = $metricName . ($labelParts !== [] ? '{' . implode(',', $labelParts) . '}' : '') . ' ' . $value;
        }
    }
}
