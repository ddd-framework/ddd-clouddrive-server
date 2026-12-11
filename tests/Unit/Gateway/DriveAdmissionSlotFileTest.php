<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Gateway;

use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotRecord;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveGatewaySubscriber;
use DDD\Tests\CloudDriveServer\Support\FakeKillDriveAdmissionSlotFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The web gateway's slot file (D3; docs/operations.md › Web gateway) against a fake `/proc`: admissions up to the slot
 * count, bind and release, expiry, a dead child's record freed only after its spool file, broken records and a short
 * file counted as occupied until reconciled; the minimum body rate.
 */
class DriveAdmissionSlotFileTest extends TestCase
{
    protected string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/drive-slot-test-' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/proc', 0700, true);
        mkdir($this->directory . '/spool', 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
        parent::tearDown();
    }

    public function testAdmissionsStopAtTheSlotCountAndAReleaseFreesOne(): void
    {
        $slotFile = $this->createSlotFile(3);
        $slotFile->initialize();
        $admissionIds = [$slotFile->admit(), $slotFile->admit(), $slotFile->admit()];
        $this->assertNotContains(null, $admissionIds);
        $this->assertNull($slotFile->admit(), 'every slot taken: 429');
        $this->addMainPoolChild(101);
        $this->assertTrue($slotFile->bind($admissionIds[0], 101));
        $slotFile->release($admissionIds[0], 101);
        $this->assertNotNull($slotFile->admit());
    }

    public function testAnAdmissionThatWasNeverBoundExpires(): void
    {
        $slotFile = $this->createSlotFile(1);
        $slotFile->initialize();
        $admissionId = (string)$slotFile->admit();
        $this->rewriteRecord(0, DriveAdmissionSlotRecord::create(DriveAdmissionSlotFile::STATE_ADMITTED, 0, time() - 11, $admissionId, 'default'));
        $this->assertNotNull($slotFile->admit(), 'the expired admission was freed');
        $this->addMainPoolChild(102);
        $this->assertFalse($slotFile->bind($admissionId, 102), 'the late bind finds no free slot: 429 at once');
    }

    public function testABindOfTheSamePidReleasesItsPredecessor(): void
    {
        $slotFile = $this->createSlotFile(2);
        $slotFile->initialize();
        $this->addMainPoolChild(103);
        $firstAdmissionId = (string)$slotFile->admit();
        $slotFile->bind($firstAdmissionId, 103);
        $secondAdmissionId = (string)$slotFile->admit();
        $slotFile->bind($secondAdmissionId, 103);
        $this->assertSame(1, $slotFile->readRecords()->countOccupied(), 'a child holds one slot at most');
    }

    public function testADeadChildsSlotIsFreedOnlyAfterItsSpoolFile(): void
    {
        $slotFile = $this->createSlotFile(1);
        $slotFile->initialize();
        $this->addMainPoolChild(104);
        $admissionId = (string)$slotFile->admit();
        $slotFile->bind($admissionId, 104);
        file_put_contents($this->directory . '/spool/phpA1B2', 'left by the killed child');
        file_put_contents($this->directory . '/spool/phpHELD', 'held by a live child');
        $this->addMainPoolChild(105, [$this->directory . '/spool/phpHELD']);
        $this->assertNull($slotFile->admit(), 'the child is alive: its slot stays');

        $this->removeProcess(104);
        $this->assertNotNull($slotFile->admit(), 'the dead child\'s slot is free again');
        $this->assertFileDoesNotExist($this->directory . '/spool/phpA1B2', 'its spool file went first');
        $this->assertFileExists($this->directory . '/spool/phpHELD', 'a spool file a live child holds is kept');
    }

    public function testAChildStillReadingItsBodyPastTheDeadlineIsEndedAndItsSlotFreed(): void
    {
        $slotFile = new FakeKillDriveAdmissionSlotFile($this->directory . '/slots', 1, $this->directory . '/spool', 900, $this->directory . '/proc');
        $slotFile->initialize();
        $this->addMainPoolChild(110);
        $admissionId = (string)$slotFile->admit();
        // a trickle: PHP's read blocks, the child's own rate check never runs
        $this->assertTrue($slotFile->bind($admissionId, 110, DriveAdmissionSlotFile::DEFAULT_TENANT_ID, time() + 60));
        $this->assertNull($slotFile->admit(), 'within its deadline the slot is held');
        $this->assertSame([], $slotFile->killedProcessIds);

        $this->rewriteRecord(0, $this->buildReadingRecord($admissionId, 110, time() - 1));
        $this->assertNotNull($slotFile->admit(), 'past the deadline: the child is ended and its slot taken');
        $this->assertSame([110], $slotFile->killedProcessIds);
    }

    public function testABodyReadWholeLosesItsDeadline(): void
    {
        $slotFile = new FakeKillDriveAdmissionSlotFile($this->directory . '/slots', 1, $this->directory . '/spool', 900, $this->directory . '/proc');
        $slotFile->initialize();
        $this->addMainPoolChild(111);
        $admissionId = (string)$slotFile->admit();
        $slotFile->bind($admissionId, 111, DriveAdmissionSlotFile::DEFAULT_TENANT_ID, time() + 1);
        $slotFile->markBodyRead($admissionId, 111);
        $this->rewriteRecord(0, DriveAdmissionSlotRecord::create(DriveAdmissionSlotFile::STATE_BOUND, 111, time() - 100, $admissionId, DriveAdmissionSlotFile::DEFAULT_TENANT_ID));
        $this->assertSame(DriveAdmissionSlotFile::STATE_BOUND, $slotFile->readRecords()->getElements()[0]->state);
        $this->assertNull($slotFile->admit(), 'a slow answer (a download) is never ended by the body deadline');
        $this->assertSame([], $slotFile->killedProcessIds);
        $this->assertSame(time() + 30 + 1024, DriveGatewaySubscriber::computeBodyDeadline(64 * 1024 * 1024, time()));
        $this->assertSame(0, DriveGatewaySubscriber::computeBodyDeadline(0, time()));
    }

    public function testAFailedSpoolSweepKeepsTheDeadChildsSlot(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads a directory of mode 0000');
        }
        $slotFile = $this->createSlotFile(1);
        $slotFile->initialize();
        $this->addMainPoolChild(112);
        $slotFile->bind((string)$slotFile->admit(), 112);
        $this->removeProcess(112);
        chmod($this->directory . '/spool', 0000);
        try {
            $this->assertNull($slotFile->admit(), 'the spool cannot be swept: the slot stays held');
        } finally {
            chmod($this->directory . '/spool', 0700);
        }
        $this->assertNotNull($slotFile->admit(), 'swept: the slot is free');
    }

    public function testABrokenRecordOrAShortFileCountsAsOccupiedUntilReconciled(): void
    {
        $slotFile = $this->createSlotFile(2);
        $slotFile->initialize();
        $this->addMainPoolChild(106);
        $this->addMainPoolChild(107);
        $contents = (string)file_get_contents($slotFile->path);
        $contents[5] = chr(ord($contents[5]) ^ 0xff);
        file_put_contents($slotFile->path, $contents);
        $this->assertNotNull($slotFile->admit(), 'the other record is free');
        $this->assertNull($slotFile->admit(), 'the broken record is occupied while live children are unaccounted for');

        file_put_contents($slotFile->path, substr((string)file_get_contents($slotFile->path), 0, 10));
        $this->assertNull($slotFile->admit(), 'a short file: occupied');

        $this->removeProcess(106);
        $this->removeProcess(107);
        $this->assertNotNull($slotFile->admit(), 'no live child left that could hold them: reconciled');
    }

    public function testAMissingFileAdmitsNothing(): void
    {
        $slotFile = $this->createSlotFile(2);
        $this->addMainPoolChild(108);
        $this->addMainPoolChild(109);
        $this->assertNull($slotFile->admit());
    }

    public function testTheMinimumRate(): void
    {
        $this->assertFalse(DriveGatewaySubscriber::isBelowMinimumRate(1024, 29.9), 'judged only after the window');
        $this->assertTrue(DriveGatewaySubscriber::isBelowMinimumRate(30 * 1024, 30.0));
        $this->assertFalse(DriveGatewaySubscriber::isBelowMinimumRate(64 * 1024 * 31, 30.5));

        $request = Request::create('/api/drive/spaces', 'POST', server: ['CONTENT_LENGTH' => '100']);
        $bodyPath = $this->directory . '/short-body';
        file_put_contents($bodyPath, str_repeat('x', 40));
        $response = (new DriveGatewaySubscriber())->readBodyAtMinimumRate($request, $bodyPath);
        $this->assertSame(408, $response?->getStatusCode(), 'a body that ends before its length');
        file_put_contents($bodyPath, str_repeat('x', 100));
        $this->assertNull((new DriveGatewaySubscriber())->readBodyAtMinimumRate($request, $bodyPath));
    }

    protected function createSlotFile(int $slotCount): DriveAdmissionSlotFile
    {
        return new DriveAdmissionSlotFile($this->directory . '/slots', $slotCount, $this->directory . '/spool', 900, $this->directory . '/proc');
    }

    /**
     * @param string[] $openPaths
     */
    protected function addMainPoolChild(int $processId, array $openPaths = []): void
    {
        mkdir($this->directory . '/proc/' . $processId . '/fd', 0700, true);
        file_put_contents($this->directory . '/proc/' . $processId . '/cmdline', DriveAdmissionSlotFile::MAIN_POOL_PROCESS_NAME . "      \0");
        foreach ($openPaths as $descriptor => $openPath) {
            symlink((string)realpath($openPath), $this->directory . '/proc/' . $processId . '/fd/' . ($descriptor + 3));
        }
    }

    protected function removeProcess(int $processId): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory . '/proc/' . $processId));
    }

    protected function buildReadingRecord(string $admissionId, int $processId, int $bodyDeadline): DriveAdmissionSlotRecord
    {
        $record = DriveAdmissionSlotRecord::create(DriveAdmissionSlotFile::STATE_READING_BODY, $processId, time() - 100, $admissionId, DriveAdmissionSlotFile::DEFAULT_TENANT_ID);
        $record->bodyDeadline = $bodyDeadline;
        return $record;
    }

    protected function rewriteRecord(int $slotIndex, DriveAdmissionSlotRecord $record): void
    {
        $contents = (string)file_get_contents($this->directory . '/slots');
        $contents = substr_replace($contents, DriveAdmissionSlotFile::packRecord($record), $slotIndex * DriveAdmissionSlotFile::RECORD_BYTES, DriveAdmissionSlotFile::RECORD_BYTES);
        file_put_contents($this->directory . '/slots', $contents);
    }
}
