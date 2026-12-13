<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRecognizedFilters;
use DDD\Infrastructure\Base\DateTime\Date;

/**
 * What the query understanding read from a search query ({@see \DDD\Domain\CloudDrive\Services\Server\DriveSearchQueryUnderstandingService}):
 * the words left to search, the kinds of its type words and wildcards, the window of its time words, and the
 * recognised filters for the answer (each with the words it took, so a client can decline it).
 */
class DriveSearchQueryUnderstanding extends ValueObject
{
    /** @var string The query without the recognised words (the words searched in names and content) */
    public string $remainingQuery = '';

    /** @var string[] Kinds of the recognised type words and wildcards (`DriveSearchRequest::KINDS`) */
    public array $kinds = [];

    /** @var Date|null First day of a recognised time word (inclusive) */
    public ?Date $changedSince = null;

    /** @var Date|null Last day of a recognised time word (inclusive) */
    public ?Date $changedUntil = null;

    /** @var DriveSearchRecognizedFilters|null The recognised filters for the answer (null on a client without them) */
    public ?DriveSearchRecognizedFilters $recognizedFilters = null;

    public function hasRecognizedFilters(): bool
    {
        return $this->kinds !== [] || $this->changedSince !== null;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
