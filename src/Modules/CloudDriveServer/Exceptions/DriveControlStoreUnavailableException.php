<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use DDD\Infrastructure\Logging\IssuesGroupDiscriminatorInterface;
use Doctrine\DBAL\Exception\DriverException;
use Throwable;

/**
 * The control store of the job queue is not available, with the reason as a stable code ({@see $reasonCode}, the
 * issues-log context key `reasonCode` and the group discriminator, so each reason is its own issue group and an alert
 * can tell a rotated password from an unreachable server; docs/operations.md › Job queue › Control store alerts).
 * Logged; thrown only by the trust check ({@see REASON_TRUST_BOUNDARY_UNVERIFIED}), whose callers turn it into the store's
 * unavailable reason or a failed `app:drive:schema:apply`.
 */
class DriveControlStoreUnavailableException extends DriveQueueControlException implements IssuesGroupDiscriminatorInterface
{
    /** The login was refused: wrong or rotated password, unknown role, no pg_hba entry (SQLSTATE 28P01 / 28000) */
    public const string REASON_AUTH_FAILED = 'CONTROL_STORE_AUTH_FAILED';

    /** No connection or no answer: server down, DNS, timeout, a statement that failed */
    public const string REASON_UNREACHABLE = 'CONTROL_STORE_UNREACHABLE';

    /** Connected, but the tables of the store are missing (`app:drive:schema:apply` not run) */
    public const string REASON_SCHEMA_MISSING = 'CONTROL_STORE_SCHEMA_MISSING';

    /**
     * Connected, but the store cannot be written: a server in recovery (standby), a control role without INSERT,
     * UPDATE or DELETE on a table, a write refused (read-only transaction, permission, disk full)
     */
    public const string REASON_NOT_WRITABLE = 'CONTROL_STORE_NOT_WRITABLE';

    /** Connected, but an application role could write the store (Control store role) */
    public const string REASON_TRUST_BOUNDARY_VIOLATED = 'CONTROL_STORE_TRUST_BOUNDARY_VIOLATED';

    /**
     * Connected, but the trust boundary cannot be proved (Control store role): an application connection that cannot
     * be opened or asked for its effective roles, or one that reaches another server than the store (or one whose
     * server identity cannot be read) without the operator's assertion `controlStore.applicationCredentialsCannotReachControlServer`
     */
    public const string REASON_TRUST_BOUNDARY_UNVERIFIED = 'CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED';

    public const array REASON_CODES = [
        self::REASON_AUTH_FAILED,
        self::REASON_UNREACHABLE,
        self::REASON_SCHEMA_MISSING,
        self::REASON_NOT_WRITABLE,
        self::REASON_TRUST_BOUNDARY_VIOLATED,
        self::REASON_TRUST_BOUNDARY_UNVERIFIED,
    ];

    /** SQLSTATEs of a refused write: read_only_sql_transaction, insufficient_privilege, disk_full */
    public const array NOT_WRITABLE_SQLSTATES = ['25006', '42501', '53100'];

    /** What PostgreSQL says when it refuses a write of a store it can read */
    public const string NOT_WRITABLE_MESSAGE_PATTERN = '/read-only transaction|permission denied for (table|relation|schema)|No space left on device|could not extend file/i';

    /** SQLSTATE class 28 (invalid authorization specification); pdo_pgsql reports a refused login as 08006 */
    public const array AUTH_FAILED_SQLSTATES = ['28P01', '28000'];

    /** What PostgreSQL and PgBouncer say when they refuse a login (pdo_pgsql gives them SQLSTATE 08006) */
    public const string AUTH_FAILED_MESSAGE_PATTERN = '/password authentication failed|authentication failed for user|no pg_hba\.conf entry|role "[^"]*" does not exist/i';

    public string $reasonCode = self::REASON_UNREACHABLE;

    /**
     * The application (or tenant) connection itself could not be opened or asked, not the store: the cause of the
     * connection's owner ({@see REASON_TRUST_BOUNDARY_UNVERIFIED})
     */
    public bool $isApplicationConnectionFailure = false;

    /** The detail of {@see $reasonCode} (without the code) */
    public string $reasonDetail = '';

    public static function withReason(string $reasonCode, string $detail): static
    {
        $driveControlStoreUnavailableException = new static('The control store of the job queue is not available: the consumers fetch nothing until it is back (' . $reasonCode . ': ' . $detail . ')');
        $driveControlStoreUnavailableException->reasonCode = $reasonCode;
        $driveControlStoreUnavailableException->reasonDetail = $detail;
        return $driveControlStoreUnavailableException;
    }

    /**
     * {@see REASON_AUTH_FAILED} when the throwable (or one it wraps) is a refused login, {@see REASON_NOT_WRITABLE} when
     * it is a refused write, else {@see REASON_UNREACHABLE}
     */
    public static function findReasonCodeOfThrowable(Throwable $throwable): string
    {
        for ($cause = $throwable; $cause !== null; $cause = $cause->getPrevious()) {
            $sqlState = $cause instanceof DriverException ? $cause->getSQLState() : null;
            if (in_array($sqlState, self::AUTH_FAILED_SQLSTATES, true) || preg_match(self::AUTH_FAILED_MESSAGE_PATTERN, $cause->getMessage()) === 1) {
                return self::REASON_AUTH_FAILED;
            }
            if (in_array($sqlState, self::NOT_WRITABLE_SQLSTATES, true) || preg_match(self::NOT_WRITABLE_MESSAGE_PATTERN, $cause->getMessage()) === 1) {
                return self::REASON_NOT_WRITABLE;
            }
        }
        return self::REASON_UNREACHABLE;
    }

    public function getIssuesGroupDiscriminator(): string
    {
        return $this->reasonCode;
    }
}
