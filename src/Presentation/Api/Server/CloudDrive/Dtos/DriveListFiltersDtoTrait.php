<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * The list filters C1 and C3 take beyond the client's request DTOs (pending client change: the client's
 * `DriveChildrenGetRequestDto` and `DriveSearchGetRequestDto` carry them from its next release on).
 */
trait DriveListFiltersDtoTrait
{
    /** @var string|null Files of any of these families, comma-separated: PDF, SPREADSHEET, DOCUMENT, PRESENTATION, CODE, TEXT, IMAGE, VECTOR, VIDEO, AUDIO, ARCHIVE, OTHER (adds to `family`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $families = null;

    /** @var string|null Changed (never changed: created) on or after this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $updatedFrom = null;

    /** @var string|null Changed (never changed: created) on or before this day (`Y-m-d`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $updatedTo = null;

    /** @var string|null Only nodes this principal created (a principal key of C18, e.g. `account:7`) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $uploadedBy = null;

    /** @var string|null `orderBy=uploader`: the creators in the host's order (by their names), comma-separated principal keys, at most 500 */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $uploaderOrder = null;

    /**
     * @var string|null Only files of these node origins, one or a comma list: UPLOAD, AGENT, COPY, IMPORT, MIGRATED (an
     *     unknown value answers 400); a recursive list then leaves folders out, a folder listing keeps its folders
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?string $origin = null;
}
