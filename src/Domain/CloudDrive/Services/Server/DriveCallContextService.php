<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Infrastructure\Services\Service;
use DDD\Symfony\Messenger\WorkerStateResetterInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The call context of the running call (docs/api.md 1.3): set once per request by the security listener after the
 * credential and the context were verified, set per job by the handlers from what the job stored at enqueue (docs/api.md
 * 4.7), and SYSTEM for the service's own commands and crons. Never carried from one request or job to the next.
 *
 * Every identity the domain code records (author, actor, trasher, creator) and every rights decision
 * ({@see \DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace::applyRightsToSpaceQuery()}) reads it here.
 */
class DriveCallContextService extends Service implements WorkerStateResetterInterface, ResetInterface
{
    /** @var string The principal of a run without a call: the service's own commands and crons */
    public const string DEFAULT_SYSTEM_JOB = 'service';

    protected ?DriveCallClaims $driveCallClaims = null;

    public static function instance(): static
    {
        /** @var static $driveCallContextService */
        $driveCallContextService = \DDD\Infrastructure\Services\DDDService::instance()->getService(static::class);
        return $driveCallContextService;
    }

    /** The context of the running call; SYSTEM (`system:service`) when none was set */
    public function getClaims(): DriveCallClaims
    {
        return $this->driveCallClaims ??= DriveCallClaims::forSystem(self::DEFAULT_SYSTEM_JOB);
    }

    public function hasVerifiedClaims(): bool
    {
        return $this->driveCallClaims !== null;
    }

    /** Sets the context and answers the previous one (restore it with {@see restoreClaims()} in `finally`) */
    public function setClaims(DriveCallClaims $driveCallClaims): ?DriveCallClaims
    {
        $previousClaims = $this->driveCallClaims;
        $this->driveCallClaims = $driveCallClaims;
        $this->applyAudience($driveCallClaims);
        return $previousClaims;
    }

    public function restoreClaims(?DriveCallClaims $previousClaims): void
    {
        $this->driveCallClaims = $previousClaims;
        $this->applyAudience($this->getClaims());
    }

    /**
     * Runs `$callable` with `$arguments` under `$driveCallClaims` and restores the previous context afterwards.
     *
     * @template T
     * @param callable(mixed ...): T $callable
     * @return T
     */
    public function runWithClaims(DriveCallClaims $driveCallClaims, callable $callable, mixed ...$arguments): mixed
    {
        $previousClaims = $this->setClaims($driveCallClaims);
        try {
            return $callable(...$arguments);
        } finally {
            $this->restoreClaims($previousClaims);
        }
    }

    public function isSystem(): bool
    {
        return $this->getClaims()->isSystem();
    }

    /** The principal the domain records as author, actor, creator; `system:<job>` in SYSTEM */
    public function getPrincipalKey(): string
    {
        return $this->getClaims()->principalKey;
    }

    public function getOnBehalfOfPrincipalKey(): ?string
    {
        return $this->getClaims()->onBehalfOfPrincipalKey;
    }

    public function getAudience(): string
    {
        return $this->getClaims()->audience;
    }

    /** Whether reads may write derived objects (renditions, sanitised SVG copies): not for a READ_ONLY credential */
    public function isDerivedObjectWriteAllowed(): bool
    {
        return !$this->getClaims()->isReadOnly();
    }

    public function resetWorkerStateForNewJob(): void
    {
        $this->driveCallClaims = null;
        $this->applyAudience($this->getClaims());
        $this->driveCallClaims = null;
    }

    public function reset(): void
    {
        $this->resetWorkerStateForNewJob();
    }

    /** The audience rules of the copied space service read the audience from there */
    protected function applyAudience(DriveCallClaims $driveCallClaims): void
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = \DDD\Infrastructure\Services\DDDService::instance()->getService(DriveSpacesService::class);
        $driveSpacesService->enableAudience($driveCallClaims->audience);
    }
}
