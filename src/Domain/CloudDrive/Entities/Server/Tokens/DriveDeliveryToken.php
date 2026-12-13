<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Tokens;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The delivery token (docs/api.md 1.5): issued by E3 (a node's version) or K13 (a blob of an EXTERNAL space), 60 s, sent
 * as `?token=` to the internal `GET /drive-content/deliveries` together with the issuing host's credential. Rights
 * were checked at issue; the use checks the blob, the trash and the variant rule again. An expired token answers 403
 * `TOKEN_EXPIRED`: the host fetches a fresh one per request (bytes always through the host).
 */
class DriveDeliveryToken extends ValueObject
{
    public ?int $driveNodeId = null;

    public ?int $driveFileVersionId = null;

    /** @var int|null K13: the blob instead of node and version */
    public ?int $driveBlobId = null;

    public ?string $fileName = null;

    public ?string $contentType = null;

    public bool $isOfficeRendition = false;

    public string $purpose = '';

    /** @var string|null A derivative of the file instead of its content (`DriveBlobDerivative::KIND_*`, a THUMBNAIL read) */
    public ?string $derivativeKind = null;

    /** @var int|null A derivative: until when the reader's browser may keep it (`Cache-Control: max-age`) */
    public ?int $cacheUntil = null;

    /**
     * @var bool A read of a folder page (a derivative, a THUMBNAIL read, an E3 issued as `X-Drive-Call-Class: preview`):
     *     its URL is the preview lane's path (`/drive-content/deliveries/preview?token=`), from which nginx takes the
     *     lane without any header; only such a token is served on that path
     */
    public bool $isPreviewLane = false;

    public string $principalKey = '';

    public ?string $onBehalfOfPrincipalKey = null;

    public string $audience = '';

    /** @var string|null The host deployment the token was issued to; only its credential may use it */
    public ?string $hostId = null;

    public int $expiresAt = 0;

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt <= ($now ?? time());
    }

    public function isOfBlob(): bool
    {
        return $this->driveBlobId !== null;
    }
}
