<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Uploads;

use DDD\Domain\Base\Entities\ValueObject;

/** Where an UPLOADING blob's bytes were: its storage key and, for parts, its multipart upload */
class DriveUploadObject extends ValueObject
{
    public string $storageKey;

    public ?string $multipartUploadId = null;

    public static function create(string $storageKey, ?string $multipartUploadId): static
    {
        $driveUploadObject = new static();
        $driveUploadObject->storageKey = $storageKey;
        $driveUploadObject->multipartUploadId = $multipartUploadId;
        return $driveUploadObject;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->storageKey . ':' . ($this->multipartUploadId ?? ''));
    }
}
