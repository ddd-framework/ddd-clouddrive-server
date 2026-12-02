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
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * L4: the monitoring's scrape in the Prometheus text format, with the service credential only (no call context; a
 * READ_ONLY credential is enough). Gauges: the waiting messages per queue (every queue of the service, `drive_failed`
 * included, empty ones as 0), the scanner (reachable, signature age, a problem), transfers prepared longer than
 * `preparedTransferWarningMinutes`, the release (docs/operations.md › Monitoring).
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
