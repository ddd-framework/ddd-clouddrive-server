<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * G6: the names a copy takes in a folder where its name is taken: `copyNameTemplate` (`%name% (copy)`) and the
 * numbered `copyNameTemplateNumbered` (`%name% (copy %number%)`)
 */
class DriveNodeCopyNameTemplates extends ValueObject
{
    public string $copyNameTemplate = '';

    public string $copyNameTemplateNumbered = '';

    public static function create(string $copyNameTemplate, string $copyNameTemplateNumbered): static
    {
        $driveNodeCopyNameTemplates = new static();
        $driveNodeCopyNameTemplates->copyNameTemplate = $copyNameTemplate;
        $driveNodeCopyNameTemplates->copyNameTemplateNumbered = $copyNameTemplateNumbered;
        return $driveNodeCopyNameTemplates;
    }
}
