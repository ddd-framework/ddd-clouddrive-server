<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One hit of the index (the best point of a node): its fused score, whether the meaning or the words found it, and its
 * payload; never trusted before PostgreSQL accepted it.
 */
class DriveIndexHit extends ValueObject
{
    public string $pointId = '';

    public float $score = 0.0;

    /** @var bool Found by the dense vector (meaning) */
    public bool $isDenseMatch = false;

    /** @var bool Found by the sparse vector (words) */
    public bool $isSparseMatch = false;

    /** @var float The engine's similarity of the node's best dense point (0 without a dense match) */
    public float $denseScore = 0.0;

    public DriveIndexPointPayload $payload;

    public function __construct()
    {
        $this->payload = new DriveIndexPointPayload();
        parent::__construct();
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->pointId);
    }
}
