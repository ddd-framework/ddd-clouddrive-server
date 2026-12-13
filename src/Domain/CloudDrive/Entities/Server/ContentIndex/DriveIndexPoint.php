<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One point of the index: its id (from tenant, node, kind and chunk, so a rewrite replaces it), its vectors and payload.
 */
class DriveIndexPoint extends ValueObject
{
    public string $pointId = '';

    /** @var float[]|null The dense vector; null where the place has none (B8) or no embedder is configured */
    public ?array $denseVector = null;

    public DriveSparseVector $sparseVector;

    public DriveIndexPointPayload $payload;

    public function __construct()
    {
        $this->sparseVector = new DriveSparseVector();
        $this->payload = new DriveIndexPointPayload();
        parent::__construct();
    }

    /** A UUID from tenant, node, kind and chunk number: one point per place in the index */
    public static function buildPointId(string $tenantId, int $driveNodeId, string $kind, int $chunkNumber): string
    {
        $hash = md5($tenantId . '|' . $driveNodeId . '|' . $kind . '|' . $chunkNumber);
        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-' . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->pointId);
    }
}
