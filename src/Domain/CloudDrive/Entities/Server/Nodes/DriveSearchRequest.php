<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest as ClientDriveSearchRequest;

/**
 * {@see ClientDriveSearchRequest} with what the server's search over several spaces applies beyond it: the node
 * origins (`origin` of the route, the filter of the file lists). Declared here until the server requires a client
 * that carries it.
 */
class DriveSearchRequest extends ClientDriveSearchRequest
{
    /** @var string[] Only files whose node origin is one of these ({@see DriveNodeListQuery::ORIGINS}); empty = every origin */
    public array $origins = [];

    /** @var int|null The search of ONE space below this folder (its subtree); the search over spaces takes none */
    public ?int $belowFolderNodeId = null;

    /** The server's request with every value of the client's */
    public static function fromClientRequest(ClientDriveSearchRequest $clientDriveSearchRequest): static
    {
        $driveSearchRequest = new static();
        foreach (get_object_vars($clientDriveSearchRequest) as $propertyName => $value) {
            $driveSearchRequest->$propertyName = $value;
        }
        return $driveSearchRequest;
    }

    public function hasFilters(): bool
    {
        return parent::hasFilters() || $this->origins !== [] || $this->belowFolderNodeId !== null;
    }
}
