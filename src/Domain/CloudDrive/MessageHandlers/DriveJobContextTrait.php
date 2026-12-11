<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;

/**
 * The context a job of the service carries (docs/api.md 4.7): the rights were checked when it was enqueued, under the
 * call's context; the job stores `principalKey`, `onBehalfOfPrincipalKey` and `audience` (for the events it writes)
 * and runs as SYSTEM without a further space-rights check. The audience rules still apply.
 */
trait DriveJobContextTrait
{
    public ?string $principalKey = null;

    public ?string $onBehalfOfPrincipalKey = null;

    public string $audience = DriveCallClaims::AUDIENCE_INTERNAL;

    /** Takes principal, on-behalf principal and audience from the current call context (at enqueue) */
    public function captureCallContext(): void
    {
        $driveCallContextService = DriveCallContextService::instance();
        $this->principalKey = $driveCallContextService->getPrincipalKey();
        $this->onBehalfOfPrincipalKey = $driveCallContextService->getOnBehalfOfPrincipalKey();
        $this->audience = $driveCallContextService->getAudience();
    }

    /** The claims the job runs under: SYSTEM (no space rights), the enqueuer's principal and audience */
    public function buildJobClaims(string $jobName): DriveCallClaims
    {
        $driveCallClaims = DriveCallClaims::forSystem($jobName);
        if ($this->principalKey !== null && $this->principalKey !== '') {
            $driveCallClaims->principalKey = $this->principalKey;
        }
        $driveCallClaims->onBehalfOfPrincipalKey = $this->onBehalfOfPrincipalKey;
        $driveCallClaims->audience = $this->audience;
        return $driveCallClaims;
    }

    /**
     * @template T
     * @param callable(mixed ...): T $callable
     * @return T
     */
    public function runWithJobClaims(string $jobName, callable $callable, mixed ...$arguments): mixed
    {
        // lease fencing: a job whose lease was taken over meanwhile never starts its work (a no-op outside a queue job)
        DriveQueueConsumerService::assertLeaseOfCurrentJobIsLive('the ' . $jobName . ' job');
        return DriveCallContextService::instance()->runWithClaims($this->buildJobClaims($jobName), $callable, ...$arguments);
    }
}
