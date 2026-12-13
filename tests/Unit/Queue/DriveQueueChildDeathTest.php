<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Queue;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueuePhaseReport;
use DDD\Domain\CloudDrive\MessageHandlers\DriveDeriveBlobMessage;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueWorkerSubscriber;
use DDD\Symfony\Commands\CloudDrive\DriveQueueSupervise;
use DDD\Tests\CloudDriveServer\Support\MemoryPhaseStreamDriveQueueConsumerService;
use PHPUnit\Framework\TestCase;

/**
 * What a supervisor knows of a child that died: the job it handled (the child's JOB line: class and ids only), the
 * cause read from its exit and its standard error, a tail fit for one log line; and the deaths a redelivered job
 * carries to its handler.
 */
class DriveQueueChildDeathTest extends TestCase
{
    public function testTheCauseOfADeathIsReadFromTheExitAndTheStandardError(): void
    {
        $this->assertSame(DriveQueueSupervise::DEATH_CAUSE_DECODER_TIME_LIMIT, DriveQueueSupervise::classifyChildDeath(1, 0, "php: time limit exceeded `Operation canceled' @ fatal/cache.c/GetImagePixelCache/1932.\n"));
        $this->assertSame(DriveQueueSupervise::DEATH_CAUSE_KILLED, DriveQueueSupervise::classifyChildDeath(-1, SIGKILL, ''));
        $this->assertSame(DriveQueueSupervise::DEATH_CAUSE_SIGNAL, DriveQueueSupervise::classifyChildDeath(-1, SIGSEGV, ''));
        $this->assertSame(DriveQueueSupervise::DEATH_CAUSE_PHP_FATAL, DriveQueueSupervise::classifyChildDeath(255, 0, 'PHP Fatal error:  Allowed memory size of 1073741824 bytes exhausted'));
        $this->assertSame(DriveQueueSupervise::DEATH_CAUSE_CONSUMER_ENDED, DriveQueueSupervise::classifyChildDeath(DriveQueueSupervise::EXIT_CODE_CONSUMER_ENDED, 0, 'The drive consumer ends before the ack: …'));
        $this->assertSame(DriveQueueSupervise::DEATH_CAUSE_EXIT, DriveQueueSupervise::classifyChildDeath(3, 0, ''));
    }

    public function testTheStandardErrorTailFitsOneLogLine(): void
    {
        $this->assertSame('first | second ? x', DriveQueueSupervise::sanitizeLogText("first\r\n\nsecond \x07 x\n", 100));
        $this->assertSame('6789', DriveQueueSupervise::sanitizeLogText('0123456789', 4), 'the end is kept');
    }

    public function testTheJobSubjectNamesIdsOnly(): void
    {
        $this->assertSame('driveBlobId=42', DriveQueueWorkerSubscriber::describeJobSubject(new DriveDeriveBlobMessage(42)));
        $this->assertNull(DriveQueueWorkerSubscriber::describeJobSubject(new DriveDeriveBlobMessage(null)));
    }

    public function testTheJobLineIsNoPhaseLineAndCarriesClassAndIds(): void
    {
        $driveQueueConsumerService = new MemoryPhaseStreamDriveQueueConsumerService();
        $driveQueueConsumerService->reportJobSubject(DriveDeriveBlobMessage::class, 'driveBlobId=42; rm -rf /');
        $driveQueueConsumerService->reportJobSubject(DriveDeriveBlobMessage::class, null);
        $lines = explode("\n", trim($driveQueueConsumerService->readWrittenLines()));
        $this->assertSame(['JOB DriveDeriveBlobMessage driveBlobId=42rm-rf', 'JOB DriveDeriveBlobMessage -'], $lines);
        $this->assertNull(DriveQueuePhaseReport::fromLine($lines[0]), 'an old reader ignores it');
    }

    public function testTheDeathsOfTheJobInHandEndWithItsLease(): void
    {
        $driveQueueConsumerService = new DriveQueueConsumerService();
        $driveQueueConsumerService->setCurrentJobDeathCount(2);
        $this->assertSame(0, $driveQueueConsumerService->getCurrentJobDeathCount(), 'no job in hand');
        $driveQueueConsumerService->setCurrentLeaseId('00000000-0000-4000-8000-000000000001');
        $driveQueueConsumerService->setCurrentJobDeathCount(2);
        $this->assertSame(2, $driveQueueConsumerService->getCurrentJobDeathCount());
        $driveQueueConsumerService->setCurrentLeaseId('00000000-0000-4000-8000-000000000002');
        $this->assertSame(0, $driveQueueConsumerService->getCurrentJobDeathCount(), 'a new lease starts at 0');
    }
}
