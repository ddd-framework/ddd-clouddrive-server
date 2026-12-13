<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What a point carries besides its vectors (plan B4: no text, no rights, no scope keys): who it belongs to (tenant,
 * space, node, blob), the facts to filter by, where its passage lies in the blob's `TEXT`, and the stamp the search
 * checks against PostgreSQL.
 */
class DriveIndexPointPayload extends ValueObject
{
    public const string KIND_FACTS = 'FACTS';

    public const string KIND_CONTENT = 'CONTENT';

    public string $tenantId = '';

    public int $driveSpaceId = 0;

    public int $driveNodeId = 0;

    public ?int $driveBlobId = null;

    /** @var int[] The folders above the node (its subtree filter, and the delete of a folder's files) */
    public array $ancestorNodeIds = [];

    public string $kind = self::KIND_FACTS;

    public int $chunkNumber = 0;

    /** @var int|null The page of the passage (1-based) */
    public ?int $page = null;

    /** @var int|null Where the passage starts in the blob's text (characters, over the pages joined by a form feed) */
    public ?int $textStart = null;

    public ?int $textLength = null;

    public ?string $family = null;

    public ?string $contentType = null;

    public ?string $extension = null;

    public ?string $createdByPrincipalKey = null;

    public ?string $origin = null;

    /** @var int|null Unix seconds of the node's last change */
    public ?int $modifiedAt = null;

    public bool $isSystem = false;

    /** @var string|null The sha256 of the `TEXT` the passage was cut from */
    public ?string $textSha256 = null;

    /** @var string The facts the point was written from (name, path, description, tags): a new value rewrites the point */
    public string $factsHash = '';

    /**
     * @var string|null The sha256 of the embedding profile and the exact text the dense vector was made from (FACTS
     * points, 3.10.0): a rewrite with the same value keeps the stored vector instead of embedding again; null on older
     * points and on points without a dense vector
     */
    public ?string $denseInputSha256 = null;

    /**
     * @var bool A passage past `chunk.maxDensePerFile`: found by its words, without a meaning vector on purpose (never
     * counted or queued as missing by `app:drive:index:fill-missing-vectors`)
     */
    public bool $isDenseSkipped = false;

    /**
     * @var int|null The characters of the whole text the passage was cut from (CONTENT points, 3.15.2): the meaning floor
     *     of a short file ({@see DriveContentIndexSettings::MEANING_FLOOR_MODE_TEXT_LENGTH}); null on older points
     *     ({@see findTextCharacters()} estimates it) and on FACTS points
     */
    public ?int $textCharacters = null;

    /**
     * @return array<string, mixed> the payload as the engine stores it (wire shape of the engine, method-local)
     */
    public function toEnginePayload(): array
    {
        return [
            'tenantId' => $this->tenantId, 'driveSpaceId' => $this->driveSpaceId, 'driveNodeId' => $this->driveNodeId,
            'driveBlobId' => $this->driveBlobId, 'ancestorNodeIds' => array_values($this->ancestorNodeIds), 'kind' => $this->kind,
            'chunkNumber' => $this->chunkNumber, 'page' => $this->page, 'textStart' => $this->textStart, 'textLength' => $this->textLength,
            'family' => $this->family, 'contentType' => $this->contentType, 'extension' => $this->extension,
            'createdByPrincipalKey' => $this->createdByPrincipalKey, 'origin' => $this->origin, 'modifiedAt' => $this->modifiedAt,
            'isSystem' => $this->isSystem, 'textSha256' => $this->textSha256, 'factsHash' => $this->factsHash,
            'denseInputSha256' => $this->denseInputSha256, 'isDenseSkipped' => $this->isDenseSkipped,
            'textCharacters' => $this->textCharacters,
        ];
    }

    /** @param array<string, mixed> $enginePayload the payload the engine answered */
    public static function fromEnginePayload(array $enginePayload): static
    {
        $payload = new static();
        $payload->tenantId = (string)($enginePayload['tenantId'] ?? '');
        $payload->driveSpaceId = (int)($enginePayload['driveSpaceId'] ?? 0);
        $payload->driveNodeId = (int)($enginePayload['driveNodeId'] ?? 0);
        $payload->driveBlobId = isset($enginePayload['driveBlobId']) ? (int)$enginePayload['driveBlobId'] : null;
        $payload->ancestorNodeIds = array_values(array_map('intval', is_array($enginePayload['ancestorNodeIds'] ?? null) ? $enginePayload['ancestorNodeIds'] : []));
        $payload->kind = (string)($enginePayload['kind'] ?? self::KIND_FACTS);
        $payload->chunkNumber = (int)($enginePayload['chunkNumber'] ?? 0);
        $payload->page = isset($enginePayload['page']) ? (int)$enginePayload['page'] : null;
        $payload->textStart = isset($enginePayload['textStart']) ? (int)$enginePayload['textStart'] : null;
        $payload->textLength = isset($enginePayload['textLength']) ? (int)$enginePayload['textLength'] : null;
        // the file's type facts: a hit's order inside its rank class reads the family (a code file's passage last)
        $payload->family = isset($enginePayload['family']) ? (string)$enginePayload['family'] : null;
        $payload->contentType = isset($enginePayload['contentType']) ? (string)$enginePayload['contentType'] : null;
        $payload->extension = isset($enginePayload['extension']) ? (string)$enginePayload['extension'] : null;
        $payload->textSha256 = isset($enginePayload['textSha256']) ? (string)$enginePayload['textSha256'] : null;
        $payload->factsHash = (string)($enginePayload['factsHash'] ?? '');
        $payload->denseInputSha256 = isset($enginePayload['denseInputSha256']) ? (string)$enginePayload['denseInputSha256'] : null;
        $payload->isDenseSkipped = ($enginePayload['isDenseSkipped'] ?? false) === true;
        $payload->textCharacters = isset($enginePayload['textCharacters']) ? (int)$enginePayload['textCharacters'] : null;
        return $payload;
    }

    /**
     * The characters of the text of a CONTENT point: {@see $textCharacters}, else (a point written before 3.15.2) the
     * passage's own length when it is the first and the text ended inside it (shorter than the chunker's break window
     * of `$chunkCharacters`: it ends at 80 % or more unless the page ends); null when not known
     */
    public function findTextCharacters(int $chunkCharacters): ?int
    {
        if ($this->kind !== self::KIND_CONTENT) {
            return null;
        }
        if ($this->textCharacters !== null) {
            return $this->textCharacters;
        }
        if ($this->chunkNumber === 0 && ($this->page ?? 1) === 1 && $this->textLength !== null && $this->textLength < (int)floor($chunkCharacters * 0.8)) {
            return (int)$this->textStart + $this->textLength;
        }
        return null;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->tenantId . ':' . $this->driveNodeId . ':' . $this->kind . ':' . $this->chunkNumber);
    }
}
