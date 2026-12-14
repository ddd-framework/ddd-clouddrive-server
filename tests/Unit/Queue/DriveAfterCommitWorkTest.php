<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Queue;

use DDD\Domain\CloudDrive\Entities\Server\Transactions\DriveAfterCommitWork;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Work queued for after a commit: named for the consumer's refusal (which code left it), and a rolled back
 * transaction drops only the work it queued itself.
 */
class DriveAfterCommitWorkTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->getDriveAfterCommitService()->discardPending();
    }

    public function testWorkIsNamedByItsMethodOrItsClosureWithFileAndLine(): void
    {
        $methodWork = DriveAfterCommitWork::create($this->deleteNothing(...), ['secret-key-never-shown']);
        $this->assertSame('DriveAfterCommitWorkTest::deleteNothing', $methodWork->describe());

        $closureWork = DriveAfterCommitWork::create(static fn (): null => null, []);
        $this->assertMatchesRegularExpression('/^DriveAfterCommitWorkTest::\{closure\} \(DriveAfterCommitWorkTest\.php:\d+\)$/', $closureWork->describe());
        $this->assertStringNotContainsString('secret-key-never-shown', $methodWork->describe(), 'never the arguments');
    }

    public function testARollbackDropsOnlyTheWorkQueuedAfterItsStart(): void
    {
        $driveAfterCommitService = $this->getDriveAfterCommitService();
        $this->setPendingWork($driveAfterCommitService, [DriveAfterCommitWork::create($this->deleteNothing(...), [])]);
        $pendingWorkCountBefore = $driveAfterCommitService->countPending();
        $this->setPendingWork($driveAfterCommitService, [
            DriveAfterCommitWork::create($this->deleteNothing(...), []),
            DriveAfterCommitWork::create(static fn (): null => null, []),
        ]);

        $driveAfterCommitService->discardPendingRegisteredAfter($pendingWorkCountBefore);

        $this->assertSame(['DriveAfterCommitWorkTest::deleteNothing'], $driveAfterCommitService->describePending());
    }

    public function deleteNothing(): void
    {
    }

    /** @param DriveAfterCommitWork[] $driveAfterCommitWorks */
    protected function setPendingWork(DriveAfterCommitService $driveAfterCommitService, array $driveAfterCommitWorks): void
    {
        (new ReflectionProperty(DriveAfterCommitService::class, 'pendingWork'))->setValue($driveAfterCommitService, $driveAfterCommitWorks);
    }

    protected function getDriveAfterCommitService(): DriveAfterCommitService
    {
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        return $driveAfterCommitService;
    }
}
