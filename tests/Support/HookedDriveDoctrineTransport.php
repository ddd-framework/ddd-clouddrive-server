<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use Closure;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransport;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantAdmission;
use Symfony\Component\Messenger\Envelope;

/**
 * The drive transport with hooks around the delete of a handled row: a consumer that dies between the recorded outcome
 * and the delete (`$beforeRowDelete` throws), a control store that fails right after the delete (`$afterRowDelete`).
 */
class HookedDriveDoctrineTransport extends DriveDoctrineTransport
{
    public ?Closure $beforeRowDelete = null;

    public ?Closure $afterRowDelete = null;

    public ?DriveControlStoreService $driveControlStoreServiceOverride = null;

    public ?DriveQueueConsumerService $driveQueueConsumerServiceOverride = null;

    public ?DriveTenantContextService $driveTenantContextServiceOverride = null;

    /** Seconds the tenant-time clock moves on at each reading (a slow tenant without a slow phase) */
    public float $secondsPerClockReading = 0.0;

    protected float $clockOffsetSeconds = 0.0;

    /** The tenant's share of the fetch deadline its admissions report as measured (null: measured) */
    public ?float $measuredTenantShareOverride = null;

    protected function findMeasuredTenantSecondsOfAdmission(DriveTenantAdmission $driveTenantAdmission): float
    {
        if ($this->measuredTenantShareOverride !== null) {
            return $this->measuredTenantShareOverride * $this->getDriveQueueSettings()->fetchDeadlineSeconds;
        }
        return parent::findMeasuredTenantSecondsOfAdmission($driveTenantAdmission);
    }

    protected function findNowSeconds(): float
    {
        $this->clockOffsetSeconds += $this->secondsPerClockReading;
        return parent::findNowSeconds() + $this->clockOffsetSeconds;
    }

    public static function forQueue(string $queueName): static
    {
        return new static(
            DriveDoctrineTransportFactory::createConnection(DriveDoctrineTransportFactory::DSN_SCHEME . 'default?queue_name=' . $queueName),
            new DriveQueueSerializer(),
            DriveDoctrineTransportFactory::DEFAULT_MAX_DELIVERIES,
            DriveDoctrineTransportFactory::FAILED_QUEUE_NAME,
            $queueName
        );
    }

    protected function deleteHandledRow(Envelope $envelope, bool $isAcknowledged): void
    {
        if ($this->beforeRowDelete !== null) {
            ($this->beforeRowDelete)();
        }
        parent::deleteHandledRow($envelope, $isAcknowledged);
        if ($this->afterRowDelete !== null) {
            ($this->afterRowDelete)();
        }
    }

    protected function getDriveControlStoreService(): DriveControlStoreService
    {
        return $this->driveControlStoreServiceOverride ?? parent::getDriveControlStoreService();
    }

    protected function getDriveTenantContextService(): DriveTenantContextService
    {
        return $this->driveTenantContextServiceOverride ?? parent::getDriveTenantContextService();
    }

    protected function getDriveQueueConsumerService(): DriveQueueConsumerService
    {
        return $this->driveQueueConsumerServiceOverride ?? parent::getDriveQueueConsumerService();
    }
}
