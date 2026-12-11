<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveMalwareScannersService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTransfersService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveReleaseHeaderSubscriber;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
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
 * (docs/operations.md › Monitoring).
 */
class DriveMetricsController extends HttpController
{
    public const string CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

    #[Get('/metrics')]
    #[Summary('DriveService Metrics')]
    #[DriveRoute(withoutContext: true)]
    public function getDriveMetrics(
        DriveMalwareScannersService $driveMalwareScannersService,
        DriveOfficeRenditionsService $driveOfficeRenditionsService,
        DriveTransfersService $driveTransfersService
    ): Response {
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
        static::addGauge($lines, 'drive_renditions_problem', 'Office renditions are enabled but not routed to a worker.', [[[], $status->renditionRoutingProblem !== null ? 1 : 0]]);
        return new Response(implode("\n", $lines) . "\n", Response::HTTP_OK, ['Content-Type' => self::CONTENT_TYPE, 'Cache-Control' => 'no-store']);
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
     * @param string[] $lines
     * @param array<int, array{0: array<string, string>, 1: int|float}> $samples labels and value
     */
    protected static function addGauge(array &$lines, string $metricName, string $help, array $samples): void
    {
        $lines[] = '# HELP ' . $metricName . ' ' . $help;
        $lines[] = '# TYPE ' . $metricName . ' gauge';
        foreach ($samples as [$labels, $value]) {
            $labelParts = [];
            foreach ($labels as $labelName => $labelValue) {
                $labelParts[] = $labelName . '="' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $labelValue) . '"';
            }
            $lines[] = $metricName . ($labelParts !== [] ? '{' . implode(',', $labelParts) . '}' : '') . ' ' . $value;
        }
    }
}
