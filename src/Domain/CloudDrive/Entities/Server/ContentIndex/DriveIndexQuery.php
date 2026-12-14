<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One query of the index: always within one tenant (the engine adapter adds the tenant to every filter and refuses a
 * query without it), the searched spaces, optional coarse filters, the query's vectors.
 */
class DriveIndexQuery extends ValueObject
{
    public string $tenantId = '';

    /** @var int[] */
    public array $driveSpaceIds = [];

    /** @var string[] Families (`DriveFileFamily`); empty = all */
    public array $families = [];

    /** @var int|null Unix seconds: changed on or after */
    public ?int $modifiedFrom = null;

    /** @var int|null Unix seconds: changed on or before */
    public ?int $modifiedTo = null;

    /** @var int|null Only files below this folder (its subtree, by the points' `ancestorNodeIds`); null = the whole spaces */
    public ?int $belowFolderNodeId = null;

    /** @var int[] Nodes already seen (a further round) */
    public array $excludedNodeIds = [];

    /** @var float[]|null */
    public ?array $denseVector = null;

    public DriveSparseVector $sparseVector;

    public float $denseScoreThreshold = 0.0;

    /** @var int The breadth of the engine's graph search for the meaning candidates (0 = the engine's default; 3.15.6) */
    public int $denseHnswEf = 0;

    /** @var float Candidates taken by the int8 copy, ranked again by the full vectors (0 = the engine's default) */
    public float $denseOversampling = 0.0;

    /** @var bool Every candidate compared with the full vectors (no graph) */
    public bool $isDenseExact = false;

    /** @var int Candidates per vector kind (chunks, not files) */
    public int $candidateLimit = 100;

    public int $limit = 100;

    public function __construct()
    {
        $this->sparseVector = new DriveSparseVector();
        parent::__construct();
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
