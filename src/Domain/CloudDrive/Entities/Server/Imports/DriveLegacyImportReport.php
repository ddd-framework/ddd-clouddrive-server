<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The result of `app:drive:import-0.9` (import, dry run or verification). Lines name ids, keys and counts, never file
 * names or other content of the export.
 */
class DriveLegacyImportReport extends ValueObject
{
    /** The rows were written and committed */
    public const string OUTCOME_IMPORTED = 'IMPORTED';

    /** Everything was written in a transaction that was rolled back: the import would succeed */
    public const string OUTCOME_DRY_RUN = 'DRY_RUN';

    /** The service already holds this export (its marker) and the verification passed: nothing written */
    public const string OUTCOME_ALREADY_IMPORTED = 'ALREADY_IMPORTED';

    /** The verification found every row, key, scope key and sequence as the export says */
    public const string OUTCOME_VERIFIED = 'VERIFIED';

    /** Refused or failed: nothing written; {@see $problems} says why */
    public const string OUTCOME_REFUSED = 'REFUSED';

    public string $outcome = self::OUTCOME_REFUSED;

    /** sha256 of the export file */
    public string $exportSha256 = '';

    /** The feed epoch before and after (docs/api.md 3.4) */
    public ?string $epochBefore = null;

    public ?string $epochAfter = null;

    public DriveLegacyImportTableCounts $tableCounts;

    /** @var string[] What was done or found */
    public array $lines = [];

    /** @var string[] Why it was refused, or what the verification found wrong */
    public array $problems = [];

    public function __construct()
    {
        $this->tableCounts = new DriveLegacyImportTableCounts();
    }

    public static function create(string $outcome, string $exportSha256): static
    {
        $driveLegacyImportReport = new static();
        $driveLegacyImportReport->outcome = $outcome;
        $driveLegacyImportReport->exportSha256 = $exportSha256;
        return $driveLegacyImportReport;
    }

    public function isSuccessful(): bool
    {
        return $this->outcome !== self::OUTCOME_REFUSED && $this->problems === [];
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->exportSha256 . ':' . $this->outcome);
    }
}
