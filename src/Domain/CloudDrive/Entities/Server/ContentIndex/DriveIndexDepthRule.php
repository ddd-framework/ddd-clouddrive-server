<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One rule of `contentIndex.depthRules`: the place it matches (space kind, audience, root folder; null matches every
 * value) and how deep its files are indexed ({@see DriveContentIndexSettings::DEPTHS}).
 */
class DriveIndexDepthRule extends ValueObject
{
    public ?string $spaceKind = null;

    public ?string $audience = null;

    /** @var string|null The name of a root folder of the space (the place below it) */
    public ?string $rootFolder = null;

    public string $depth = DriveContentIndexSettings::DEPTH_CONTENT;

    /** @param array<string, mixed> $ruleConfig one rule of the setting (internal configuration array) */
    public static function fromArray(array $ruleConfig): static
    {
        $driveIndexDepthRule = new static();
        foreach (['spaceKind', 'audience', 'rootFolder'] as $keyName) {
            $value = $ruleConfig[$keyName] ?? null;
            $driveIndexDepthRule->$keyName = is_string($value) && $value !== '' ? $value : null;
        }
        $depth = strtolower(trim((string)($ruleConfig['depth'] ?? '')));
        // an unknown depth is the safest one: nothing of the place is indexed
        $driveIndexDepthRule->depth = in_array($depth, DriveContentIndexSettings::DEPTHS, true) ? $depth : DriveContentIndexSettings::DEPTH_OFF;
        return $driveIndexDepthRule;
    }

    public function matches(?string $spaceKind, ?string $audience, ?string $rootFolderName): bool
    {
        return ($this->spaceKind === null || $this->spaceKind === $spaceKind)
            && ($this->audience === null || strtoupper($this->audience) === strtoupper((string)$audience))
            && ($this->rootFolder === null || $this->rootFolder === $rootFolderName);
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
