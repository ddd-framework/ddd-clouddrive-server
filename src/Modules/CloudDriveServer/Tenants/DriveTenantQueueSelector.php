<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The order in which a consumer of one queue asks the tenants for a job (docs/operations.md › Tenants › Job queue):
 *
 * 1. only served tenants whose breaker is closed and whose queue may hold a due row (a hint, or unknown);
 * 2. never a tenant that already runs its burst on this queue;
 * 3. first the tenants below their reserved share, least recently served first;
 * 4. then the others (burst work), least recently served first — but only while the consumers that stay free after
 *    this one still cover the reserved shares the other tenants with work do not use (Σ reserved ≤ consumers − 1 is
 *    checked when the file is loaded).
 *
 * Pure: the caller passes the registry, the states, the time and the live consumers. Running counts include the
 * admissions of fetches in progress, so two consumers never both take a tenant's last burst slot.
 */
#[Exclude]
class DriveTenantQueueSelector
{
    /**
     * @param string[] $openBreakerTenantIds tenants not to ask (open breaker, quarantined queue, stalled, tried this round)
     * @return string[] tenant ids in the order to ask
     */
    public static function orderTenantsToAsk(
        DriveTenantRegistry $driveTenantRegistry,
        DriveTenantQueueStates $driveTenantQueueStates,
        string $queueName,
        int $now,
        array $openBreakerTenantIds = [],
        int $consumerCount = 1,
    ): array {
        // the live consumers as measured (heartbeats and the asking consumer), never the file's number: when they
        // drop, burst work stops before reserved work does
        $belowReservedTenants = [];
        $burstTenants = [];
        $unusedReservedByTenantId = [];
        foreach ($driveTenantRegistry->tenants->getElements() as $driveTenant) {
            if (!$driveTenant->isEnabled || in_array($driveTenant->id, $openBreakerTenantIds, true)) {
                continue;
            }
            $driveTenantShare = $driveTenant->shares->findShareOfPool($queueName);
            $driveTenantQueueState = $driveTenantQueueStates->findStateOfTenant($driveTenant->id);
            if (!$driveTenantQueueState->mayHaveDueWork($now)) {
                continue;
            }
            $unusedReservedByTenantId[$driveTenant->id] = max(0, $driveTenantShare->reserved - $driveTenantQueueState->runningCount);
            if ($driveTenantQueueState->runningCount >= $driveTenantShare->burst) {
                continue;
            }
            if ($driveTenantQueueState->runningCount < $driveTenantShare->reserved) {
                $belowReservedTenants[$driveTenant->id] = $driveTenantQueueState->lastServedAt;
            } else {
                $burstTenants[$driveTenant->id] = $driveTenantQueueState->lastServedAt;
            }
        }
        asort($belowReservedTenants);
        asort($burstTenants);
        $freeConsumersAfterThis = $consumerCount - $driveTenantQueueStates->countRunning() - 1;
        $orderedTenantIds = array_map('strval', array_keys($belowReservedTenants));
        foreach (array_keys($burstTenants) as $burstTenantId) {
            $unusedReservedOfOthers = array_sum($unusedReservedByTenantId) - ($unusedReservedByTenantId[$burstTenantId] ?? 0);
            if ($freeConsumersAfterThis >= $unusedReservedOfOthers) {
                $orderedTenantIds[] = (string)$burstTenantId;
            }
        }
        return $orderedTenantIds;
    }

    /**
     * The consumers missing on `$queueName` for the reserved shares to hold: max(0, Σ reserved of the served tenants
     * + 1 − `$liveConsumerCount`) (the platform rule Σ reserved ≤ live − 1; `drive_consumers_reservation_deficit`)
     */
    public static function findReservationDeficit(DriveTenantRegistry $driveTenantRegistry, string $queueName, int $liveConsumerCount): int
    {
        $reservedSum = 0;
        foreach ($driveTenantRegistry->tenants->getElements() as $driveTenant) {
            if ($driveTenant->isEnabled) {
                $reservedSum += $driveTenant->shares->findShareOfPool($queueName)->reserved;
            }
        }
        return max(0, $reservedSum + 1 - $liveConsumerCount);
    }

    /** @return string[] the job queues tenants share (the file's `platform.consumers` and the drive's queues) */
    public static function getQueueNamesWithShares(DriveTenantRegistry $driveTenantRegistry): array
    {
        return array_values(array_unique([...DriveTenantRegistryLoader::QUEUE_POOLS, ...$driveTenantRegistry->platform->getQueueNames()]));
    }
}
