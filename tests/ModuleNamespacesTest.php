<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer;

use DDD\Testing\Modules\ModuleNamespacesTestCase;
use DDD\Testing\Modules\ModuleNamespaceViolation;

/**
 * No class or config file of the server package is shipped by Core, the client or another module.
 *
 * Since client 0.10 no class is shipped by both packages (0.9.0 still shipped the server's message handlers and
 * `app:drive:*` commands). The list stays for a future transition and only shrinks: a listed class that is no
 * duplicate any more fails the test.
 */
class ModuleNamespacesTest extends ModuleNamespacesTestCase
{
    /** @var string[] accepted duplicates during a transition (none) */
    public const array DUPLICATES_PENDING_CLIENT_CHANGE = [];

    protected function getProjectDirectory(): string
    {
        return dirname(__DIR__);
    }

    public function testNoClassIsShippedByTwoPackages(): void
    {
        $unexpectedViolations = [];
        $pendingDuplicatesFound = [];
        foreach ($this->checkPackages()->filterByKind(ModuleNamespaceViolation::KIND_DUPLICATE_CLASS)->getElements() as $moduleNamespaceViolation) {
            $className = $this->findClassName($moduleNamespaceViolation);
            if (in_array($className, self::DUPLICATES_PENDING_CLIENT_CHANGE, true)) {
                $pendingDuplicatesFound[] = $className;
                continue;
            }
            $unexpectedViolations[] = $moduleNamespaceViolation->describe();
        }
        self::assertSame([], $unexpectedViolations, "Rename one of them or move it into the owning package:\n" . implode("\n", $unexpectedViolations));
        $resolvedDuplicates = array_values(array_diff(self::DUPLICATES_PENDING_CLIENT_CHANGE, $pendingDuplicatesFound));
        self::assertSame([], $resolvedDuplicates, 'The client no longer ships these: remove them from DUPLICATES_PENDING_CLIENT_CHANGE.');
    }

    protected function findClassName(ModuleNamespaceViolation $moduleNamespaceViolation): string
    {
        return preg_match('/([A-Za-z0-9_\\\\]+)$/', trim(explode(' is shipped', $moduleNamespaceViolation->subject)[0]), $match) === 1 ? ltrim($match[1], '\\') : $moduleNamespaceViolation->subject;
    }
}
