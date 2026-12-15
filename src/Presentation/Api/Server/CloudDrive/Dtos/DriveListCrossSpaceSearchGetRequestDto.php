<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchRequest;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\DriveNodesController;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * C4: the client's request with `includeSystem` ({@see DriveIncludeSystemDtoTrait}) and the list filters of C1 the
 * search applies in every path: `origin`, `createdFrom`, `createdTo`, `uploadedBy`, `createdByMe`; and the caller's
 * deadline ({@see DriveSearchDeadlineDtoTrait})
 */
class DriveListCrossSpaceSearchGetRequestDto extends DriveCrossSpaceSearchGetRequestDto
{
    use DriveIncludeSystemDtoTrait, DriveSearchDeadlineDtoTrait;

    /**
     * @var string|null Only files of these node origins, one or a comma list: UPLOAD, AGENT, COPY, IMPORT, MIGRATED (an
     *     unknown value answers 400); folders are then left out
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $origin = null;

    /** @var string|null Created on or after this day (`Y-m-d`, a whole day in `timeZone`; another form answers 400) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $createdFrom = null;

    /** @var string|null Created on or before this day (`Y-m-d`, a whole day in `timeZone`; another form answers 400) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $createdTo = null;

    /** @var string|null Only nodes created by this principal (a principal key; an unknown one finds nothing) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $uploadedBy = null;

    /** @var bool|null true: only nodes created by the caller (the principal of the call's context) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?bool $createdByMe = null;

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
        $driveSearchRequest->createdFrom = DriveNodesController::parseDriveListDate($this->createdFrom, DriveSearchRequest::FILTER_CREATED_FROM);
        $driveSearchRequest->createdTo = DriveNodesController::parseDriveListDate($this->createdTo, DriveSearchRequest::FILTER_CREATED_TO);
        $driveSearchRequest->uploadedByPrincipalKey = $this->uploadedBy !== null && trim($this->uploadedBy) !== '' ? trim($this->uploadedBy) : null;
        $driveSearchRequest->createdByMe = (bool)$this->createdByMe;
        $driveSearchRequest->deadlineMilliseconds = $this->deadlineMilliseconds;
        return $driveSearchRequest;
    }
}
