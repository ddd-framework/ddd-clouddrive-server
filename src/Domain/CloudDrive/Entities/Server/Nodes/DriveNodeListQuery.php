<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode as ClientDriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery as ClientDriveNodeListQuery;
use DDD\Infrastructure\Base\DateTime\Date;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * {@see ClientDriveNodeListQuery} with principal keys instead of account ids (docs/api.md 3.1: every `…AccountId` becomes
 * `…PrincipalKey`, every name beside it is null in the service's answer and filled by the client). Until the client
 * carries these fields (pending client change), the server answers with this subclass; the account ids stay null.
 *
 * Also pending in the client: the orders `updated`, `kind`, `extension`, `status`, `uploader`, several families
 * (`families`, with CODE and OTHER) and the uploader filter and order (`uploadedByPrincipalKey`, `uploaderOrder`).
 */
class DriveNodeListQuery extends ClientDriveNodeListQuery
{
    /** @var string Changed (never changed: created) */
    public const string ORDER_BY_UPDATED = 'updated';

    /** @var string The family in {@see DriveFileFamily::FAMILIES} order, then the extension, then the name */
    public const string ORDER_BY_KIND = 'kind';

    /** @var string The extension, then the name */
    public const string ORDER_BY_EXTENSION = 'extension';

    /** @var string The scan status of the shown version: clean, uploading, pending, failed, blocked, infected, purging; then the name */
    public const string ORDER_BY_STATUS = 'status';

    /** @var string The creator in the host's order of `uploaderOrder` (its names), unlisted ones by key, none last; then the name */
    public const string ORDER_BY_UPLOADER = 'uploader';

    /** @var string[] Every order a list takes */
    public const array ORDER_BY_VALUES = [
        self::ORDER_BY_NAME, self::ORDER_BY_CREATED, self::ORDER_BY_UPDATED, self::ORDER_BY_SIZE, self::ORDER_BY_KIND,
        self::ORDER_BY_EXTENSION, self::ORDER_BY_STATUS, self::ORDER_BY_UPLOADER,
    ];

    /** @var int The most principal keys of `uploaderOrder` */
    public const int MAX_UPLOADER_ORDER_KEYS = 500;

    /** @var string|null Only nodes created by this principal (`createdByMe` reads the context's principal) (principal key); the client resolves the name */
    public ?string $createdByPrincipalKey = null;

    /** @var string[] Files of any of these families ({@see DriveFileFamily::FAMILIES}, OTHER included); `family` adds to them */
    public array $families = [];

    /** @var string|null Only nodes created by this principal (the uploader filter, any principal the caller names) */
    public ?string $uploadedByPrincipalKey = null;

    /** @var string[] The host's order of creators for `orderBy=uploader` (its sorted display names, as principal keys) */
    public array $uploaderOrder = [];

    /**
     * @var string[] Only files whose node origin is one of these ({@see \DDD\Domain\CloudDrive\Entities\Nodes\DriveNode}
     *     `ORIGIN_*`, {@see ORIGINS}); empty = every origin. A recursive list then leaves folders out, a folder listing
     *     keeps its folders
     */
    public array $origins = [];

    /** @var string[] Every origin the `origin` filter takes */
    public const array ORIGINS = [
        ClientDriveNode::ORIGIN_UPLOAD, ClientDriveNode::ORIGIN_AGENT, ClientDriveNode::ORIGIN_COPY,
        ClientDriveNode::ORIGIN_IMPORT, ClientDriveNode::ORIGIN_MIGRATED,
    ];

    /** PDFs without a text layer that OCR did not read (the client's `DriveSearchUnreadableFiles::KIND_SCANNED_PDF`) */
    public const string UNREADABLE_SCANNED_PDF = 'SCANNED_PDF';

    /** Pictures without description, tags or machine caption (`DriveSearchUnreadableFiles::KIND_PICTURE_WITHOUT_DESCRIPTION`) */
    public const string UNREADABLE_PICTURE_WITHOUT_DESCRIPTION = 'PICTURE_WITHOUT_DESCRIPTION';

    /** @var string[] Every kind of {@see $unreadableKinds} */
    public const array UNREADABLE_KINDS = [self::UNREADABLE_SCANNED_PDF, self::UNREADABLE_PICTURE_WITHOUT_DESCRIPTION];

    /**
     * @var string[] Only the files whose content the index cannot read, of these kinds (`DriveSearchUnreadableFiles::KINDS`
     *     of the client: SCANNED_PDF, PICTURE_WITHOUT_DESCRIPTION); empty = every node. Folders drop out
     */
    public array $unreadableKinds = [];

    /**
     * @var string|null The caller's time zone (`timeZone` of a search): the day filters (`createdFrom` … `modifiedTo`)
     *     and the facets' periods are whole days in it (3.15.3; before, the day was read in the zone the times are
     *     stored in, UTC, so a file changed at 00:10 in Berlin was not "today"). Null or unknown: UTC
     */
    public ?string $timeZone = null;

    /** The first moment of a day of the caller's zone ({@see $timeZone}), as a stored time (the PHP default zone, UTC on a server) */
    public function buildStoredStartOfDay(Date $day): string
    {
        return (new DateTimeImmutable($day->format('Y-m-d') . ' 00:00:00', $this->findTimeZone()))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    /** The last second of a day of the caller's zone ({@see $timeZone}), as a stored time (the PHP default zone, UTC on a server) */
    public function buildStoredEndOfDay(Date $day): string
    {
        return (new DateTimeImmutable($day->format('Y-m-d') . ' 00:00:00', $this->findTimeZone()))->modify('+1 day')->modify('-1 second')
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    /** The caller's time zone ({@see $timeZone}), UTC when none or unknown */
    public function findTimeZone(): DateTimeZone
    {
        try {
            return new DateTimeZone($this->timeZone !== null && $this->timeZone !== '' ? $this->timeZone : 'UTC');
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    /** @return string[] `families` and `family` together, upper case, without repeats */
    public function findFamilies(): array
    {
        $families = $this->families;
        if ($this->family !== null) {
            $families[] = $this->family;
        }
        return array_values(array_unique(array_map(static fn(string $family): string => strtoupper(trim($family)), array_filter($families, static fn(string $family): bool => trim($family) !== ''))));
    }

    public function isUnfiltered(): bool
    {
        return parent::isUnfiltered() && $this->families === [] && $this->uploadedByPrincipalKey === null && $this->origins === [] && $this->unreadableKinds === [];
    }

    public function isPlainFolderListing(): bool
    {
        return parent::isPlainFolderListing() && $this->families === [] && $this->uploadedByPrincipalKey === null && $this->origins === [] && $this->unreadableKinds === [];
    }
}
