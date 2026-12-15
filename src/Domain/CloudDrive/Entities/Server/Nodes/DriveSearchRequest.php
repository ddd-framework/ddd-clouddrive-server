<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest as ClientDriveSearchRequest;
use DDD\Infrastructure\Base\DateTime\Date;

/**
 * {@see ClientDriveSearchRequest} with what the server's search applies beyond it, in every path (names and content,
 * one space and several): the node origins (`origin`), the creation window (`createdFrom`, `createdTo`) and the
 * creator (`uploadedBy`, `createdByMe`), the filters of the file lists. Declared here until the server requires a
 * client that carries them.
 */
class DriveSearchRequest extends ClientDriveSearchRequest
{
    /** The query parameter of the node origins (C3, C4) */
    public const string FILTER_ORIGIN = 'origin';

    /** Created on or after this day (C3, C4) */
    public const string FILTER_CREATED_FROM = 'createdFrom';

    /** Created on or before this day (C3, C4) */
    public const string FILTER_CREATED_TO = 'createdTo';

    /** Created by this principal (C3, C4) */
    public const string FILTER_UPLOADED_BY = 'uploadedBy';

    /** Created by the caller (C3, C4) */
    public const string FILTER_CREATED_BY_ME = 'createdByMe';

    /** @var string[] The filters the server's search applies beyond {@see ClientDriveSearchRequest::OWN_SPACE_FILTERS}, by their query parameters */
    public const array SERVER_FILTERS = [
        self::FILTER_ORIGIN, self::FILTER_CREATED_FROM, self::FILTER_CREATED_TO, self::FILTER_UPLOADED_BY, self::FILTER_CREATED_BY_ME,
    ];

    /** @var string[] Only files whose node origin is one of these ({@see DriveNodeListQuery::ORIGINS}); empty = every origin */
    public array $origins = [];

    /** @var int|null The search of ONE space below this folder (its subtree); the search over spaces takes none */
    public ?int $belowFolderNodeId = null;

    /** @var Date|null Created on or after this day (a whole day in the request's `timeZone`, as the lists read it) */
    public ?Date $createdFrom = null;

    /** @var Date|null Created on or before this day (a whole day in the request's `timeZone`) */
    public ?Date $createdTo = null;

    /** @var string|null Only nodes created by this principal (the uploader filter, any principal key the caller names) */
    public ?string $uploadedByPrincipalKey = null;

    /** @var bool Only nodes created by the caller: the principal of the call's context */
    public bool $createdByMe = false;

    /**
     * @var int|null Milliseconds the caller still waits for the answer (`deadlineMilliseconds`, 3.16.1): passages,
     *     the spelling run, counts and facets only while time is left; null = no deadline
     */
    public ?int $deadlineMilliseconds = null;

    /** The server's request with every value of the client's */
    public static function fromClientRequest(ClientDriveSearchRequest $clientDriveSearchRequest): static
    {
        $driveSearchRequest = new static();
        foreach (get_object_vars($clientDriveSearchRequest) as $propertyName => $value) {
            $driveSearchRequest->$propertyName = $value;
        }
        return $driveSearchRequest;
    }

    /** True when the request names a filter of {@see SERVER_FILTERS} */
    public function hasServerFilters(): bool
    {
        return $this->origins !== [] || $this->createdFrom !== null || $this->createdTo !== null
            || $this->uploadedByPrincipalKey !== null || $this->createdByMe;
    }

    public function hasFilters(): bool
    {
        return parent::hasFilters() || $this->hasServerFilters() || $this->belowFolderNodeId !== null;
    }
}
