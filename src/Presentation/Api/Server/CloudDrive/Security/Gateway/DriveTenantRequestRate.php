<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security\Gateway;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantLimits;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The request budgets of a tenant, per pod (docs/operations.md › Tenants › Limits): a counter per tenant, budget and
 * minute in the gateway pool's APCu, checked at the admission. Without APCu (or without a limit) every request passes:
 * the tenant's web slots still bound it.
 *
 * - **Three budgets, counted apart** ({@see findBudgetOfServerParameters()}): {@see BUDGET_PREVIEW} (a delivery read of
 *   the preview lane and the E3 issue `POST /api/drive/deliveries` sent as `X-Drive-Call-Class: preview`),
 *   {@see BUDGET_BACKGROUND} (`X-Drive-Call-Class: background`) and {@see BUDGET_INTERACTIVE} (every other call,
 *   `limits.requestsPerMinute`). A page of 200 tiles or a wave of tool runs never uses up the interactive budget.
 * - **A request counts once, and only when it is admitted:** a request refused for its rate, for no free slot or an
 *   unusable slot file gives its count back ({@see giveBack()}), so a caller that retries a slot refusal is not
 *   counted for every attempt. nginx asks the admission once per client request (the internal redirect to the front
 *   controller and the refusal location carry no `auth_request`).
 */
#[Exclude]
class DriveTenantRequestRate
{
    public const string KEY_PREFIX = 'clouddrive.platform.rate.';

    /** Every call that is no preview read and not sent as background: `limits.requestsPerMinute` */
    public const string BUDGET_INTERACTIVE = 'interactive';

    /** Calls sent with `X-Drive-Call-Class: background`: `limits.backgroundRequestsPerMinute` */
    public const string BUDGET_BACKGROUND = 'background';

    /** Preview reads (the preview lane and the E3 issue of a preview): `limits.previewRequestsPerMinute` */
    public const string BUDGET_PREVIEW = 'preview';

    /**
     * The preview budget of a tenant that sets `requestsPerMinute` but not `previewRequestsPerMinute` (at least its
     * `requestsPerMinute`): a folder page of 200 tiles is 400 requests (E3 and the delivery of each tile), so a person
     * can page through about 15 folders a minute on one pod
     */
    public const int DEFAULT_PREVIEW_REQUESTS_PER_MINUTE = 6000;

    /** The path of E3 (`POST /api/drive/deliveries`): sent as `preview`, it is the issue of a preview read */
    public const string DELIVERY_ISSUE_PATH = '/api/drive/deliveries';

    /** Counts this request against the interactive budget and answers whether it is within the requests of the minute */
    public static function countAndCheck(string $tenantId, ?int $requestsPerMinute, ?int $now = null): bool
    {
        return static::countAndCheckOfBudget($tenantId, self::BUDGET_INTERACTIVE, $requestsPerMinute, $now);
    }

    /**
     * Counts this request against `$budget` of the tenant and answers whether it is within the requests of the minute;
     * a request above it is not counted (its count is given back at once)
     */
    public static function countAndCheckOfBudget(string $tenantId, string $budget, ?int $requestsPerMinute, ?int $now = null): bool
    {
        if ($requestsPerMinute === null || !static::isCounting()) {
            return true;
        }
        $key = static::buildCounterKey($tenantId, $budget, $now ?? time());
        apcu_add($key, 0, 120);
        $count = apcu_inc($key);
        if ($count === false) {
            return true;
        }
        if ($count > $requestsPerMinute) {
            apcu_dec($key);
            return false;
        }
        return true;
    }

    /**
     * Gives back the count of a request {@see countAndCheckOfBudget()} counted at `$now` and the admission then refused
     * (no free slot, slot file unusable): only admitted requests use the budget
     */
    public static function giveBack(string $tenantId, string $budget, ?int $requestsPerMinute, int $now): void
    {
        if ($requestsPerMinute === null || !static::isCounting()) {
            return;
        }
        $key = static::buildCounterKey($tenantId, $budget, $now);
        if (apcu_fetch($key) > 0) {
            apcu_dec($key);
        }
    }

    /** The requests of the tenant's `$budget` counted in the minute of `$now` (0 without APCu) */
    public static function findCountOfMinute(string $tenantId, string $budget, ?int $now = null): int
    {
        if (!static::isCounting()) {
            return 0;
        }
        $count = apcu_fetch(static::buildCounterKey($tenantId, $budget, $now ?? time()));
        return is_int($count) ? $count : 0;
    }

    /**
     * The APCu key of a counter: the interactive budget keeps the key of 3.4.0
     * (`clouddrive.platform.rate.<tenant>.<minute>`), the others carry their name
     */
    public static function buildCounterKey(string $tenantId, string $budget, int $now): string
    {
        $minute = intdiv($now, 60);
        return $budget === self::BUDGET_INTERACTIVE
            ? self::KEY_PREFIX . $tenantId . '.' . $minute
            : self::KEY_PREFIX . $budget . '.' . $tenantId . '.' . $minute;
    }

    /**
     * The budget of the request whose server parameters these are: {@see BUDGET_PREVIEW} on the preview lane
     * (`DRIVE_SLOT_LANE` preview) and for E3 ({@see DELIVERY_ISSUE_PATH}) sent as `preview`; {@see BUDGET_BACKGROUND}
     * for a call sent as `background`; else {@see BUDGET_INTERACTIVE} (`preview` on any other route included)
     */
    public static function findBudgetOfServerParameters(array $serverParameters): string
    {
        if (($serverParameters[DriveAdmissionSlotFile::LANE_PARAMETER] ?? null) === DriveAdmissionSlotFile::LANE_PREVIEW) {
            return self::BUDGET_PREVIEW;
        }
        $headerValue = $serverParameters['HTTP_' . strtoupper(str_replace('-', '_', DriveAdmissionSlotFile::CALL_CLASS_HEADER))] ?? null;
        $callClass = strtolower(trim(is_string($headerValue) ? $headerValue : ''));
        if ($callClass === DriveAdmissionSlotFile::CALL_CLASS_PREVIEW) {
            $requestPath = parse_url((string)($serverParameters['REQUEST_URI'] ?? ''), PHP_URL_PATH);
            return $requestPath === self::DELIVERY_ISSUE_PATH ? self::BUDGET_PREVIEW : self::BUDGET_INTERACTIVE;
        }
        return $callClass === DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND ? self::BUDGET_BACKGROUND : self::BUDGET_INTERACTIVE;
    }

    /**
     * The requests per minute of `$budget` under the tenant's limits; null = no limit. Interactive:
     * `requestsPerMinute`. Background: `backgroundRequestsPerMinute`, else `requestsPerMinute` (a counter of its own).
     * Preview: `previewRequestsPerMinute`, else the larger of {@see DEFAULT_PREVIEW_REQUESTS_PER_MINUTE} and
     * `requestsPerMinute`. A tenant without `requestsPerMinute` has a limit only where it sets one.
     */
    public static function findRequestsPerMinuteOfBudget(?DriveTenantLimits $driveTenantLimits, string $budget): ?int
    {
        if ($driveTenantLimits === null) {
            return null;
        }
        return match ($budget) {
            self::BUDGET_BACKGROUND => $driveTenantLimits->backgroundRequestsPerMinute ?? $driveTenantLimits->requestsPerMinute,
            self::BUDGET_PREVIEW => $driveTenantLimits->previewRequestsPerMinute
                ?? ($driveTenantLimits->requestsPerMinute !== null ? max(self::DEFAULT_PREVIEW_REQUESTS_PER_MINUTE, $driveTenantLimits->requestsPerMinute) : null),
            default => $driveTenantLimits->requestsPerMinute,
        };
    }

    /** The seconds until the next minute of the counter starts (1 to 60): the `Retry-After` of a rate refusal */
    public static function findSecondsUntilNextMinute(?int $now = null): int
    {
        return 60 - (($now ?? time()) % 60);
    }

    /** Whether the counters live: APCu loaded and enabled in this process */
    protected static function isCounting(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }
}
