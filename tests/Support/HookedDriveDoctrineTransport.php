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

    /** The tenant's share of its admissions' time, as measured (null: measured) */
    public ?float $measuredTenantShareOverride = null;

    protected function findTenantShareOfAdmission(DriveTenantAdmission $driveTenantAdmission): float
    {
        return $this->measuredTenantShareOverride ?? parent::findTenantShareOfAdmission($driveTenantAdmission);
    }

    /** Called before each attribution of the fetch (`true`: the platform's time), e.g. to let time pass in a span */
    public ?Closure $beforeAttribution = null;

    /** Lets the tenant-time clock move on (a phase that took this long) */
    public function advanceClockSeconds(float $seconds): void
    {
        $this->clockOffsetSeconds += $seconds;
    }

    protected function attributeFetchTo(DriveTenantAdmission $driveTenantAdmission, bool $isPlatformTime): void
    {
        if ($this->beforeAttribution !== null) {
            ($this->beforeAttribution)($isPlatformTime);
        }
        parent::attributeFetchTo($driveTenantAdmission, $isPlatformTime);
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
