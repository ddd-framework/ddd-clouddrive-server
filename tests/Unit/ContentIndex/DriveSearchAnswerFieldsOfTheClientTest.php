<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchService;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The search answer is built into the installed client's classes, and a field the client does not declare is dropped
 * without a word ({@see DriveSearchService::setPropertyWhenKnown()}): 3.15.2 shipped with client 2.14.0 locked, and
 * `meaningPendingFileCount`, `isMeaningPending` and a null `isReadByOcr` never reached an answer. Every field the
 * service sets must exist in the client the lock installs.
 */
class DriveSearchAnswerFieldsOfTheClientTest extends TestCase
{
    public function testEveryAnswerFieldTheServiceSetsIsDeclaredByTheInstalledClient(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/src/Domain/CloudDrive/Services/Server/DriveSearchService.php');
        preg_match_all('/setPropertyWhenKnown\(\$(driveSearchResult|driveNodeListItem), \'([A-Za-z]+)\'/', $source, $matches, PREG_SET_ORDER);
        $this->assertNotEmpty($matches);
        $classesByVariable = ['driveSearchResult' => DriveSearchResult::class, 'driveNodeListItem' => DriveNodeListItem::class];
        $missing = [];
        foreach ($matches as [, $variable, $propertyName]) {
            if (!property_exists($classesByVariable[$variable], $propertyName)) {
                $missing[] = $classesByVariable[$variable] . '::$' . $propertyName;
            }
        }
        $this->assertSame([], array_values(array_unique($missing)), 'raise the floor of mgamadeus/ddd-clouddrive in composer.json and the lock');
        $this->assertTrue((new ReflectionProperty(DriveNodeListItem::class, 'isReadByOcr'))->getType()?->allowsNull() ?? false, 'isReadByOcr must take null (not known past the passage limit)');
    }
}
