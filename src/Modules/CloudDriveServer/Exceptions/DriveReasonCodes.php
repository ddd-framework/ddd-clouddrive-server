<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

/** The reason codes of docs/api.md (sections 2 and 4) */
class DriveReasonCodes
{
    public const string CREDENTIAL_MISSING = 'CREDENTIAL_MISSING';
    public const string CREDENTIAL_UNKNOWN = 'CREDENTIAL_UNKNOWN';
    public const string CONTEXT_MISSING = 'CONTEXT_MISSING';
    public const string CONTEXT_INVALID = 'CONTEXT_INVALID';
    public const string CONTEXT_EXPIRED = 'CONTEXT_EXPIRED';
    public const string CONTEXT_ISSUER_MISMATCH = 'CONTEXT_ISSUER_MISMATCH';
    public const string CONTEXT_BINDING_MISMATCH = 'CONTEXT_BINDING_MISMATCH';
    public const string CONTEXT_ID_UNKNOWN = 'CONTEXT_ID_UNKNOWN';
    public const string READ_ONLY_CREDENTIAL = 'READ_ONLY_CREDENTIAL';

    /** A TRANSFER credential outside the working-copy byte routes (docs/api.md 1.2) */
    public const string TRANSFER_CREDENTIAL = 'TRANSFER_CREDENTIAL';

    /** Multi-tenant mode: the caller's tenant cannot be served now (breaker open, secrets not verified) */
    public const string TENANT_UNAVAILABLE = 'TENANT_UNAVAILABLE';

    /** A write lost a deadlock or serialization conflict on every try (503 with `Retry-After: 1`): nothing was saved, send it again */
    public const string DATABASE_CONTENTION = 'DATABASE_CONTENTION';
    public const string SYSTEM_ONLY = 'SYSTEM_ONLY';
    public const string OPERATION_KEY_REQUIRED = 'OPERATION_KEY_REQUIRED';
    public const string OPERATION_KEY_INVALID = 'OPERATION_KEY_INVALID';
    public const string OPERATION_KEY_MISMATCH = 'OPERATION_KEY_MISMATCH';
    public const string OPERATION_IN_PROGRESS = 'OPERATION_IN_PROGRESS';
    public const string NODE_LOCKED_BY_TRANSFER = 'NODE_LOCKED_BY_TRANSFER';
    public const string TRANSFER_NOT_PREPARED = 'TRANSFER_NOT_PREPARED';

    /** A version in the trash on its own: restore it from the trash before restoring it as the current version or reading it */
    public const string VERSION_TRASHED = 'VERSION_TRASHED';
    public const string TOKEN_INVALID = 'TOKEN_INVALID';
    public const string TOKEN_TOO_LONG = 'TOKEN_TOO_LONG';

    /** A genuine byte token whose 60 s (delivery) or upload lifetime is over: the host asks for a fresh one */
    public const string TOKEN_EXPIRED = 'TOKEN_EXPIRED';
    public const string EXTERNAL_SPACE_BLOB = 'EXTERNAL_SPACE_BLOB';
    public const string NOT_EXTERNAL_SPACE = 'NOT_EXTERNAL_SPACE';
    /** F5 `providerMalwareScanMaxBytes` without a copy's import origin (`fileWrite.origin` IMPORT and `importProvider`), or not above 0 */
    public const string PROVIDER_SCAN_CLAIM_INVALID = 'PROVIDER_SCAN_CLAIM_INVALID';
    public const string UPLOAD_NOT_CANCELLABLE = 'UPLOAD_NOT_CANCELLABLE';

    /** F3, I16: the upload was completed or given up while a single PUT's bytes arrived; that content was discarded */
    public const string UPLOAD_COMPLETED = 'UPLOAD_COMPLETED';
    public const string CONTENT_MD5_MISMATCH = 'CONTENT_MD5_MISMATCH';
    public const string CONTENT_LENGTH_REQUIRED = 'CONTENT_LENGTH_REQUIRED';

    /** K16: a version or a working-copy entry still uses the blob */
    public const string BLOB_IN_USE = 'BLOB_IN_USE';

    /** C8, C9, C10, G1, F5, F7: the target folder is in the trash */
    public const string FOLDER_TRASHED = 'FOLDER_TRASHED';

    /** F5, F7, K11: the blob was marked for purge meanwhile (a reused released blob the purge took) */
    public const string BLOB_PURGED = 'BLOB_PURGED';

    /**
     * D4, F7, K15: the blob of a released version has no object in the store (a restore or an object import that has
     * not reached it, lost data); the file is listed, its bytes cannot be read or copied. 404.
     */
    public const string CONTENT_OBJECT_MISSING = 'CONTENT_OBJECT_MISSING';

    /** D4: the version is larger than the `maxBytes` of the read (nothing was read). 404 */
    public const string CONTENT_TOO_LARGE = 'CONTENT_TOO_LARGE';

    /** J1: the cursor is of another epoch of the drive database (restore, other cluster) or beyond its newest transaction */
    public const string CURSOR_FROM_OTHER_EPOCH = 'CURSOR_FROM_OTHER_EPOCH';

    /** C20: the cursor is no keyset cursor of the trash over every space (`k:…`). 400 */
    public const string INVALID_CURSOR = 'INVALID_CURSOR';

    /** E5, K18: the archive would hold more files or bytes than `archives` allows, or more selected nodes. 400 */
    public const string ARCHIVE_LIMIT_EXCEEDED = 'ARCHIVE_LIMIT_EXCEEDED';

    /** E5, K18: none of the selected files can go into an archive (not released, not found). 400 */
    public const string ARCHIVE_EMPTY = 'ARCHIVE_EMPTY';

    /**
     * C8, C9, C10, C17, F5, F7, G1, G6, I10, H: a new or changed name holds a control, text-direction or invisible
     * character (`DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN`). 400; a stored name keeps working
     */
    public const string NAME_UNSAFE_CHARACTERS = 'NAME_UNSAFE_CHARACTERS';

    /** K19, K20: machine captions are off for this tenant (`contentIndex.captions.enabled`) or previews are off. 409 */
    public const string CAPTIONS_OFF = 'CAPTIONS_OFF';

    /** K20: the file's current version holds another blob than the caption was made from (a new version came). 409 */
    public const string CAPTION_BLOB_CHANGED = 'CAPTION_BLOB_CHANGED';
}
