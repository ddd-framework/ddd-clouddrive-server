<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Base\Controller\HttpController;

/**
 * The base of the service's JSON controllers (`/api/drive`, docs/api.md 2). Access, modes, operation keys and the
 * transaction are {@see Security\DriveRequestSubscriber}'s, read from each action's {@see Security\DriveRoute}; the
 * audience of the context is set with the claims. A controller holds only the route's own logic.
 */
abstract class DriveServiceController extends HttpController
{
    /**
     * Whether a list shows system nodes: `includeSystem` as asked (`false` hides them for everyone); not given, a
     * caller with MANAGE on the space sees them, others do not
     */
    public static function resolveIncludeSystem(?bool $includeSystem, DriveSpacesService $driveSpacesService, DriveSpace $driveSpace): bool
    {
        return $includeSystem ?? $driveSpacesService->hasRightOnSpace($driveSpace, DBDriveSpace::RIGHT_MANAGE);
    }

    /**
     * A node the caller may read (404 otherwise, docs/api.md 4.4)
     *
     * @throws NotFoundException
     */
    protected function requireDriveNode(int $driveNodeId, DriveNodesService $driveNodesService): DriveNode
    {
        $driveNode = $driveNodesService->find($driveNodeId, false);
        if (!$driveNode instanceof DriveNode) {
            throw new NotFoundException(sprintf('Drive node %d not found.', $driveNodeId));
        }
        return $driveNode;
    }

    /**
     * A node of the path's space (a node of another space answers 404, docs/api.md 4.4)
     *
     * @throws NotFoundException
     */
    protected function requireDriveNodeOfSpace(int $driveNodeId, int $driveSpaceId, DriveNodesService $driveNodesService): DriveNode
    {
        $driveNode = $this->requireDriveNode($driveNodeId, $driveNodesService);
        if ((int)$driveNode->driveSpaceId !== $driveSpaceId) {
            throw new NotFoundException(sprintf('Drive node %d not found in space %d.', $driveNodeId, $driveSpaceId));
        }
        return $driveNode;
    }

    /**
     * The elements of a body list as arrays (the DTO hydration gives the objects of a list as `stdClass`)
     *
     * @param array<int, mixed> $list
     * @return array<int, mixed>
     */
    public static function toArrays(array $list): array
    {
        return array_map(static fn(mixed $element): mixed => is_object($element) ? json_decode((string)json_encode($element), true) : $element, array_values($list));
    }
}
