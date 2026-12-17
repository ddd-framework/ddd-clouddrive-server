<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Versions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * The write fields of a version a caller may name (F5 / F7 / I10; pending client change). `copiedFrom*`
 * is honoured only for SYSTEM callers (a person cannot forge a copy's origin); F7 sets it from the source itself.
 */
class DriveFileWriteFields extends ValueObject
{
    public ?string $origin = null;

    public ?bool $isContentUntrusted = null;

    public ?string $conversationKey = null;

    public ?int $copiedFromNodeId = null;

    public ?int $copiedFromVersionId = null;

    public ?string $workingCopyKey = null;

    public bool $ignoresExpectedVersion = false;

    public bool $isBulk = false;

    public ?string $importSourceName = null;

    public ?string $importSourceReference = null;

    public ?int $importAgentConnectionId = null;

    public ?string $importProvider = null;

    /**
     * @var int|null F5's `providerMalwareScanMaxBytes` (a top-level field of the request, never read from `fileWrite`):
     *     the provider's malware check of a copy from a connected drive, up to this many bytes; set by the F5 controller
     *     only ({@see \DDD\Presentation\Api\Server\CloudDrive\DriveUploadsController::completeDriveUpload()})
     */
    public ?int $providerMalwareScanMaxBytes = null;

    /**
     * Copies the fields onto a write; `$isSystemCaller` false drops `copiedFrom*`
     */
    public function applyTo(DriveFileWrite $driveFileWrite, bool $isSystemCaller): void
    {
        if ($this->origin !== null && $this->origin !== '') {
            $driveFileWrite->origin = $this->origin;
        }
        if ($this->isContentUntrusted !== null) {
            // a write is never made trusted by its caller: a shared space's content stays untrusted
            $driveFileWrite->isContentUntrusted = $driveFileWrite->isContentUntrusted || $this->isContentUntrusted;
        }
        $driveFileWrite->conversationKey = $this->conversationKey ?? $driveFileWrite->conversationKey;
        $driveFileWrite->workingCopyKey = $this->workingCopyKey ?? $driveFileWrite->workingCopyKey;
        $driveFileWrite->ignoresExpectedVersion = $driveFileWrite->ignoresExpectedVersion || $this->ignoresExpectedVersion;
        $driveFileWrite->isBulk = $this->isBulk;
        $driveFileWrite->importSourceName = $this->importSourceName;
        $driveFileWrite->importSourceReference = $this->importSourceReference;
        $driveFileWrite->importAgentConnectionId = $this->importAgentConnectionId;
        $driveFileWrite->importProvider = $this->importProvider;
        $driveFileWrite->providerMalwareScanMaxBytes = $this->providerMalwareScanMaxBytes;
        if ($isSystemCaller) {
            $driveFileWrite->copiedFromNodeId = $this->copiedFromNodeId;
            $driveFileWrite->copiedFromVersionId = $this->copiedFromVersionId;
        }
    }

    /**
     * @param array<string, mixed>|null $data the JSON object of a request
     * @throws BadRequestException an `origin` that is none of the five
     */
    public static function fromRequestArray(?array $data): ?static
    {
        if ($data === null) {
            return null;
        }
        $driveFileWriteFields = new static();
        foreach (['origin', 'conversationKey', 'workingCopyKey', 'importSourceName', 'importSourceReference', 'importProvider'] as $textField) {
            $driveFileWriteFields->$textField = isset($data[$textField]) && is_scalar($data[$textField]) ? mb_substr((string)$data[$textField], 0, 512) : null;
        }
        $driveFileWriteFields->origin = static::requireKnownOrigin($driveFileWriteFields->origin);
        foreach (['copiedFromNodeId', 'copiedFromVersionId', 'importAgentConnectionId'] as $idField) {
            $driveFileWriteFields->$idField = isset($data[$idField]) && is_numeric($data[$idField]) ? (int)$data[$idField] : null;
        }
        $driveFileWriteFields->isContentUntrusted = isset($data['isContentUntrusted']) ? (bool)$data['isContentUntrusted'] : null;
        $driveFileWriteFields->ignoresExpectedVersion = (bool)($data['ignoresExpectedVersion'] ?? false);
        $driveFileWriteFields->isBulk = (bool)($data['isBulk'] ?? false);
        return $driveFileWriteFields;
    }

    /**
     * `$origin` when it is one of {@see DriveNodeListQuery::ORIGINS} (or null / empty: none named)
     *
     * @throws BadRequestException any other value (the column holds 32 characters, lists filter by the five)
     */
    public static function requireKnownOrigin(?string $origin): ?string
    {
        if ($origin === null || $origin === '') {
            return null;
        }
        if (!in_array($origin, DriveNodeListQuery::ORIGINS, true)) {
            throw new BadRequestException(sprintf('Unknown origin "%s"; one of %s.', mb_substr($origin, 0, 40), implode(', ', DriveNodeListQuery::ORIGINS)));
        }
        return $origin;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(md5((string)json_encode([$this->origin, $this->workingCopyKey, $this->conversationKey])));
    }
}
