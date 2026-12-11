<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The identity of one sent queue row, under the queue MAC (docs/operations.md › Job queue): every send writes a NEW
 * one ({@see DriveQueueSerializer::encode()}): a retry keeps every other stamp (Messenger's retry listener) but gets
 * its own `uuid`, so the replay ledger never refuses it; `originUuid` is the first send's uuid and is carried into
 * retries, so the deaths of one job are counted together. `sentAt` bounds the age of a row, `keyId` names the queue
 * key that signed it.
 */
#[Exclude]
class DriveMessageIdentityStamp implements StampInterface
{
    public function __construct(
        public readonly string $uuid,
        public readonly string $originUuid,
        public readonly int $sentAt,
        public readonly string $keyId
    ) {
    }

    /** A fresh identity for a send: a new uuid, the origin of the previous identity when the row is a retry */
    public static function forSend(?self $previousIdentity, string $keyId): static
    {
        $uuid = static::generateUuid();
        return new static($uuid, $previousIdentity?->originUuid ?? $uuid, time(), $keyId);
    }

    /** A random version-4 UUID */
    public static function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
    }

    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) === 1;
    }
}
