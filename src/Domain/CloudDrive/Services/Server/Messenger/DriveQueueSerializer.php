<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveContentTokensService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\MessageTypeAwareSerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;

/**
 * The serializer of every drive transport (`framework.messenger.serializer.default_serializer`; docs/operations.md ›
 * Job queue): Symfony's `SigningSerializer` around {@see DriveQueueJsonCodec}. A row written by anyone who holds only
 * the database credentials is refused before its body is decoded.
 *
 * - **Key.** HMAC-SHA256 with the queue key derived from `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`
 *   ({@see DriveContentTokensService::getQueueSigningKeys()}): the first secret signs, every listed one verifies, so a
 *   rotation of the token secrets is also a queue key rotation (re-sign with `app:drive:queue:resign` before the old
 *   secret leaves the list). The signature covers the body, `type` and every `X-Message-Stamp-*` header.
 * - **Identity.** Every encode drops the identity stamp the envelope carries and adds a new one
 *   ({@see DriveMessageIdentityStamp::forSend()}): a retry gets its own uuid and keeps its `originUuid`.
 * - **Size first.** Body and headers above `queue.maxRowBytes` are refused before any decode
 *   ({@see DriveQueueRowRefusedException::REASON_OVERSIZED}); the drive transport checks it in SQL before it reads a row.
 * - **Legacy.** A 1.0.x row (PHP-serialized, unsigned) is refused as {@see DriveQueueRowRefusedException::REASON_LEGACY_FORMAT},
 *   never unserialized here.
 */
class DriveQueueSerializer implements SerializerInterface, MessageTypeAwareSerializerInterface
{
    public const string SIGNATURE_HEADER = 'Body-Sign';

    public const string SIGNATURE_ALGORITHM = 'sha256';

    /** The largest row (body plus headers) a consumer reads, when the setting `queue.maxRowBytes` is missing */
    public const int DEFAULT_MAX_ROW_BYTES = 64 * 1024;

    public const string KEY_ID_CONTEXT = 'clouddrive-queue-key-id:';

    /**
     * The headers of a row besides the `X-Message-Stamp-*` ones that {@see authenticateIdentityOfRow()} keeps: the
     * signed `type`, the signature and its algorithm, the codec's content type
     */
    public const array SIGNED_ROW_HEADER_NAMES = [DriveQueueJsonCodec::TYPE_HEADER, self::SIGNATURE_HEADER, 'Sign-Algo', DriveQueueJsonCodec::CONTENT_TYPE_HEADER];

    public function encode(Envelope $envelope): array
    {
        $signingKeys = $this->getSigningKeys();
        $signingKey = $signingKeys[0];
        $identity = DriveMessageIdentityStamp::forSend($envelope->last(DriveMessageIdentityStamp::class), static::buildKeyId($signingKey));
        $envelope = $envelope->withoutAll(DriveMessageIdentityStamp::class)->with($identity);
        return $this->createSigningSerializer($signingKey)->encode($envelope);
    }

    /**
     * Signs a decoded row again with the current key, keeping its identity (`uuid`, `originUuid`, `sentAt`; only
     * `keyId` changes): a re-sign is no new send, so the replay ledger and `queue.maxMessageAgeSeconds` still refuse a
     * copy of a handled row (`app:drive:queue:resign` after a key rotation). An envelope without an identity gets a
     * new one.
     *
     * @return array<string, mixed>
     */
    public function encodeKeepingIdentity(Envelope $envelope): array
    {
        $signingKey = $this->getSigningKeys()[0];
        $previousIdentity = $envelope->last(DriveMessageIdentityStamp::class);
        $identity = $previousIdentity instanceof DriveMessageIdentityStamp
            ? new DriveMessageIdentityStamp($previousIdentity->uuid, $previousIdentity->originUuid, $previousIdentity->sentAt, static::buildKeyId($signingKey))
            : DriveMessageIdentityStamp::forSend(null, static::buildKeyId($signingKey));
        $envelope = $envelope->withoutAll(DriveMessageIdentityStamp::class)->with($identity);
        return $this->createSigningSerializer($signingKey)->encode($envelope);
    }

    /**
     * @throws DriveQueueRowRefusedException
     */
    public function decode(array $encodedEnvelope): Envelope
    {
        $body = $encodedEnvelope['body'] ?? '';
        $headers = is_array($encodedEnvelope['headers'] ?? null) ? $encodedEnvelope['headers'] : [];
        $rowBytes = strlen(is_string($body) ? $body : '') + strlen((string)json_encode($headers));
        if ($rowBytes > static::findMaxRowBytes()) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_OVERSIZED, "{$rowBytes} bytes");
        }
        if (static::isLegacyRow($encodedEnvelope)) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_LEGACY_FORMAT, 'a PHP-serialized row of 1.0.x');
        }
        return $this->decodeVerifiedRow(is_string($body) ? $body : '', $headers);
    }

    /**
     * The identity of a row whose signature verifies, whatever its size and whatever unsigned headers were added to it;
     * null when no key verifies it (or it is no row of this codec). Reads only the parts the MAC covers (the body,
     * `type`, the `X-Message-Stamp-*` headers) and the signature: a large unsigned header that makes the row refused as
     * OVERSIZED in the queue does not hide a job whose identity is authentic (`app:drive:queue:discard-failed` writes
     * such a uuid into the ledger before it deletes the row). Never used to run a job: a consumer refuses the row.
     *
     * @param array<string, mixed> $encodedEnvelope the row's `body` and decoded `headers` (internal helper input)
     */
    public function authenticateIdentityOfRow(array $encodedEnvelope): ?DriveMessageIdentityStamp
    {
        $body = $encodedEnvelope['body'] ?? null;
        $headers = is_array($encodedEnvelope['headers'] ?? null) ? $encodedEnvelope['headers'] : [];
        if (!is_string($body)) {
            return null;
        }
        $signedHeaders = [];
        foreach ($headers as $headerName => $headerValue) {
            if (in_array($headerName, self::SIGNED_ROW_HEADER_NAMES, true)
                || (is_string($headerName) && str_starts_with($headerName, DriveQueueJsonCodec::STAMP_HEADER_PREFIX))) {
                $signedHeaders[$headerName] = $headerValue;
            }
        }
        try {
            $identity = $this->decodeVerifiedRow($body, $signedHeaders)->last(DriveMessageIdentityStamp::class);
        } catch (DriveQueueRowRefusedException) {
            return null;
        }
        return $identity instanceof DriveMessageIdentityStamp ? $identity : null;
    }

    /**
     * Verifies the MAC under every queue key and decodes the row (no size or legacy check)
     *
     * @param array<string, mixed> $headers
     * @throws DriveQueueRowRefusedException
     */
    protected function decodeVerifiedRow(string $body, array $headers): Envelope
    {
        if (!is_string($headers[self::SIGNATURE_HEADER] ?? null)) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, 'no signature');
        }
        foreach ($this->getSigningKeys() as $signingKey) {
            try {
                $envelope = $this->createSigningSerializer($signingKey)->decode(['body' => $body, 'headers' => $headers]);
            } catch (DriveQueueRowRefusedException $driveQueueRowRefusedException) {
                throw $driveQueueRowRefusedException;
            } catch (MessageDecodingFailedException) {
                continue;
            }
            $identity = $envelope->last(DriveMessageIdentityStamp::class);
            if (!$identity instanceof DriveMessageIdentityStamp || !hash_equals(static::buildKeyId($signingKey), $identity->keyId)) {
                throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, 'no identity of the verifying key');
            }
            return $envelope;
        }
        throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, 'the signature verifies under no queue key');
    }

    public function getMessageType(array $encodedEnvelope): ?string
    {
        return (new DriveQueueJsonCodec())->getMessageType($encodedEnvelope);
    }

    /** The key id of the key that signs now (the first secret) */
    public function getCurrentKeyId(): string
    {
        return static::buildKeyId($this->getSigningKeys()[0]);
    }

    /** @return string[] the key ids of every key that verifies, the signing one first */
    public function getVerifyingKeyIds(): array
    {
        return array_map(static::buildKeyId(...), $this->getSigningKeys());
    }

    /** The first 16 hex characters of a hash of the key: names a key in the identity stamp and the metrics */
    public static function buildKeyId(string $signingKey): string
    {
        return substr(hash('sha256', self::KEY_ID_CONTEXT . $signingKey), 0, 16);
    }

    /**
     * Whether an encoded row is one of 1.0.x: unsigned, not this codec's, a PHP-serialized body
     *
     * @param array<string, mixed> $encodedEnvelope
     */
    public static function isLegacyRow(array $encodedEnvelope): bool
    {
        $headers = is_array($encodedEnvelope['headers'] ?? null) ? $encodedEnvelope['headers'] : [];
        $body = $encodedEnvelope['body'] ?? null;
        if (isset($headers[self::SIGNATURE_HEADER]) || ($headers[DriveQueueJsonCodec::CONTENT_TYPE_HEADER] ?? null) === DriveQueueJsonCodec::CONTENT_TYPE || !is_string($body)) {
            return false;
        }
        if (preg_match('/^(O|C|a):\d+:/', $body) === 1) {
            return true;
        }
        // Symfony's PHP serializer writes a body that is not UTF-8 as base64
        $decodedPrefix = base64_decode(substr($body, 0, 64), true);
        return !str_ends_with($body, '}') && is_string($decodedPrefix) && preg_match('/^(O|C|a):\d+:/', $decodedPrefix) === 1;
    }

    /** `CloudDrive.Server.settings.queue.maxRowBytes`: the largest row a consumer reads (default 64 KiB) */
    public static function findMaxRowBytes(): int
    {
        $maxRowBytes = DriveServerSettings::get('settings.queue.maxRowBytes');
        return is_numeric($maxRowBytes) && (int)$maxRowBytes > 0 ? (int)$maxRowBytes : self::DEFAULT_MAX_ROW_BYTES;
    }

    protected function createSigningSerializer(string $signingKey): SigningSerializer
    {
        return new SigningSerializer(new DriveQueueJsonCodec(), bin2hex($signingKey), DriveQueueJsonCodec::MESSAGE_CLASSES, self::SIGNATURE_ALGORITHM);
    }

    /** @return non-empty-list<string> */
    protected function getSigningKeys(): array
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return array_values($driveContentTokensService->getQueueSigningKeys());
    }
}
