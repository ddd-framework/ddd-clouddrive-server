<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use Attribute;

/**
 * The API facts of one JSON route of the service (docs/api.md 2), read by {@see DriveRequestSubscriber}
 * before the controller runs:
 * - `mutating`: a READ_ONLY credential answers 403 `READ_ONLY_CREDENTIAL`;
 * - `systemOnly`: a USER context answers 403 `SYSTEM_ONLY` (1.4);
 * - `operationKey`: `X-Drive-Operation-Key` is required (4.2), the route runs in one transaction with its operation
 *   record, and a replay rebuilds the answer from the stored ids by `resultKind`;
 * - `withoutContext`: the route takes the credential only (A1 checks the JWS of its body itself);
 * - `platformCredential`: multi-tenant, the platform credential (monitoring) is taken as well; it enters no tenant
 *   (`/metrics`: the platform view).
 */
#[Attribute(Attribute::TARGET_METHOD)]
class DriveRoute
{
    /** The answer holds `driveNode` (`DriveNodeGetResponseDto`) */
    public const string RESULT_NODE = 'NODE';

    /** The answer holds `driveSpace` (`DriveSpaceGetResponseDto`) */
    public const string RESULT_SPACE = 'SPACE';

    /** The answer holds `driveWorkingCopy` */
    public const string RESULT_WORKING_COPY = 'WORKING_COPY';

    /** The answer holds `driveBlob` (K10's shape) */
    public const string RESULT_BLOB = 'BLOB';

    /** The answer holds `reservation` (an upload reservation; a replay issues a fresh upload token) */
    public const string RESULT_UPLOAD = 'UPLOAD';

    /**
     * The answer holds `stagedUploads` (I8): stored are the working copy and the path and blob id of each upload, never
     * a token; a replay issues fresh working-copy tokens
     */
    public const string RESULT_STAGE = 'STAGE';

    /** The answer holds `result` with `driveTransferId` */
    public const string RESULT_TRANSFER = 'TRANSFER';

    /** The answer is ids and per-item results only (bulk results, commit results, erase): stored as answered */
    public const string RESULT_RAW = 'RAW';

    public function __construct(
        public bool $mutating = false,
        public bool $systemOnly = false,
        public bool $operationKey = false,
        public string $resultKind = self::RESULT_RAW,
        public bool $withoutContext = false,
        public bool $platformCredential = false,
    ) {
    }
}
