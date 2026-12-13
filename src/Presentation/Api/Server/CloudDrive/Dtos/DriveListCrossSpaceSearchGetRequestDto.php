<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchRequest;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\DriveNodesController;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** C4: the client's request with `includeSystem` ({@see DriveIncludeSystemDtoTrait}) and `origin` */
class DriveListCrossSpaceSearchGetRequestDto extends DriveCrossSpaceSearchGetRequestDto
{
    use DriveIncludeSystemDtoTrait;

    /**
     * @var string|null Only files of these node origins, one or a comma list: UPLOAD, AGENT, COPY, IMPORT, MIGRATED (an
     *     unknown value answers 400); folders are then left out
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $origin = null;

    /**
     * @throws BadRequestException
     */
    public function buildSearchRequest(): DriveSearchRequest
    {
        $driveSearchRequest = DriveSearchRequest::fromClientRequest(parent::buildSearchRequest());
        $driveSearchRequest->origins = DriveNodesController::parseDriveListValues($this->origin, true);
        $unknownOrigins = array_values(array_diff($driveSearchRequest->origins, DriveNodeListQuery::ORIGINS));
        if ($unknownOrigins !== []) {
            throw new BadRequestException(sprintf('Unknown origin "%s"; one of %s.', $unknownOrigins[0], implode(', ', DriveNodeListQuery::ORIGINS)));
        }
        return $driveSearchRequest;
    }
}
