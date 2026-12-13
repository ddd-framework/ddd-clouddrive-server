<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Gateway;

use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotRecord;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionTenantShares;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantShare;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionUnavailableException;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveGatewaySubscriber;
use DDD\Tests\CloudDriveServer\Support\FailingWriteDriveAdmissionSlotFile;
use DDD\Tests\CloudDriveServer\Support\FakeKillDriveAdmissionSlotFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The web gateway's slot file (D3; docs/operations.md › Web gateway) against a fake `/proc`: admissions up to the slot
 * count, bind and release, expiry, a dead child's record freed only after its spool file, broken records and a short
 * file counted as occupied until reconciled; the body progress rule; the start that empties the spool first; the
 * minimum body rate.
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

    public function testEachCallClassKeepsItsReserveAgainstTheOther(): void
    {
        $slotFile = new DriveAdmissionSlotFile($this->directory . '/slots', 6, $this->directory . '/spool', 900, $this->directory . '/proc', 2, 2);
        $slotFile->initialize();
        $backgroundAdmissionIds = [];
        while (($backgroundAdmissionId = $slotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND)) !== null) {
            $backgroundAdmissionIds[] = $backgroundAdmissionId;
        }
        $this->assertCount(4, $backgroundAdmissionIds, 'a wave of background calls leaves the 2 interactive slots');
        $this->assertNotNull($slotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE));
        $this->assertNotNull($slotFile->admit(), 'a call without a class is interactive');
        $this->assertNull($slotFile->admit(), 'every slot taken');

        // the other way round: interactive reads leave the background reserve
        $slotFile->initialize();
        $interactiveCount = 0;
        while ($slotFile->admitCallOfClass('anything') !== null) {
            $interactiveCount++;
        }
        $this->assertSame(4, $interactiveCount);
        $this->addMainPoolChild(140);
        $backgroundAdmissionId = (string)$slotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND);
        $this->assertNotSame('', $backgroundAdmissionId);
        $this->assertTrue($slotFile->bindCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND, $backgroundAdmissionId, 140));
        $records = $slotFile->readRecords();
        $this->assertSame(1, $records->countHeldOfCallClass(DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND), 'the class survives the record file');
        $this->assertSame(4, $records->countHeldOfCallClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE));
        $this->assertNotNull($slotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND));
        $this->assertNull($slotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND));
    }

    public function testTheReservesComeFromTheServerParametersAndStayBelowHalfTheSlots(): void
    {
        $slotFile = DriveAdmissionSlotFile::fromServerParameters([DriveAdmissionSlotFile::SLOT_FILE_PARAMETER => $this->directory . '/slots', DriveAdmissionSlotFile::SLOT_COUNT_PARAMETER => '14']);
        $this->assertSame(DriveAdmissionSlotFile::DEFAULT_RESERVED_SLOTS_PER_CALL_CLASS, $slotFile->getReservedSlotsOfCallClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE));
        $this->assertSame(DriveAdmissionSlotFile::DEFAULT_RESERVED_SLOTS_PER_CALL_CLASS, $slotFile->getReservedSlotsOfCallClass(DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND));
        $slotFile = DriveAdmissionSlotFile::fromServerParameters([
            DriveAdmissionSlotFile::SLOT_COUNT_PARAMETER => '14',
            DriveAdmissionSlotFile::RESERVED_INTERACTIVE_PARAMETER => '0',
            DriveAdmissionSlotFile::RESERVED_BACKGROUND_PARAMETER => '40',
        ]);
        $this->assertSame(0, $slotFile->getReservedSlotsOfCallClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE));
        $this->assertSame(6, $slotFile->getReservedSlotsOfCallClass(DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND), 'at most half of the slots but one');
        $this->assertSame(DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND, DriveAdmissionSlotFile::findCallClassOfServerParameters(['HTTP_X_DRIVE_CALL_CLASS' => ' Background ']));
        $this->assertSame(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE, DriveAdmissionSlotFile::findCallClassOfServerParameters([]));
        $this->assertSame(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE, DriveAdmissionSlotFile::findCallClassOfServerParameters(['HTTP_X_DRIVE_CALL_CLASS' => 'urgent']));
    }

    public function testANoSlotRefusalOfTheBindCarriesRetryAfter(): void
    {
        $slotFile = $this->createSlotFile(1);
        $slotFile->initialize();
        $this->assertNotNull($slotFile->admit());
        $request = Request::create('/api/drive/spaces/1', 'GET', [], [], [], [
            'DRIVE_GATEWAY' => '1',
            DriveAdmissionSlotFile::SLOT_FILE_PARAMETER => $this->directory . '/slots',
            DriveAdmissionSlotFile::SLOT_COUNT_PARAMETER => '1',
            DriveAdmissionSlotFile::ADMISSION_ID_PARAMETER => str_repeat('a', 32),
        ]);
        $refusalResponse = (new DriveGatewaySubscriber())->bindAdmission($request);
        $this->assertNotNull($refusalResponse);
        $this->assertSame(429, $refusalResponse->getStatusCode());
        $this->assertSame((string)DriveGatewaySubscriber::NO_SLOT_RETRY_AFTER_SECONDS, $refusalResponse->headers->get('Retry-After'));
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

    public function testALateBindOnAFreshSlotKeepsTheTenantsShare(): void
    {
        // review finding: a bind after the admission expired took any free slot, past the tenant's burst
        $driveAdmissionTenantShares = new DriveAdmissionTenantShares();
        $driveAdmissionTenantShares->setShareOfTenant('tenant-a', new DriveTenantShare(DriveTenantShare::POOL_WEB, 0, 1));
        $driveAdmissionTenantShares->setShareOfTenant('tenant-b', new DriveTenantShare(DriveTenantShare::POOL_WEB, 1, 2));
        $slotFile = $this->createSlotFile(3);
        $slotFile->initialize();
        $lateAdmissionId = (string)$slotFile->admit('tenant-a', $driveAdmissionTenantShares);
        $this->rewriteRecord(0, DriveAdmissionSlotRecord::create(DriveAdmissionSlotFile::STATE_ADMITTED, 0, time() - 11, $lateAdmissionId, 'tenant-a'));
        $secondAdmissionId = (string)$slotFile->admit('tenant-a', $driveAdmissionTenantShares);
        $this->addMainPoolChild(130);
        $this->assertTrue($slotFile->bind($secondAdmissionId, 130, 'tenant-a', 0, $driveAdmissionTenantShares));
        $this->addMainPoolChild(131);
        $this->assertFalse($slotFile->bind($lateAdmissionId, 131, 'tenant-a', 0, $driveAdmissionTenantShares), 'tenant-a is at its burst');
        $this->assertSame(1, $slotFile->readRecords()->countHeldByTenant()['tenant-a'] ?? 0);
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

    public function testAByteTrickleOfALargeDeclaredBodyIsEndedAfterOneWindow(): void
    {
        $slotFile = new FakeKillDriveAdmissionSlotFile($this->directory . '/slots', 1, $this->directory . '/spool', 900, $this->directory . '/proc');
        $slotFile->initialize();
        $this->addMainPoolChild(110);
        $this->setReadBytes(110, 50000);
        $admissionId = (string)$slotFile->admit();
        // 64 MiB declared, then one byte every 5 s: PHP's read blocks, the child's own rate check never runs
        $this->assertTrue($slotFile->bind($admissionId, 110, DriveAdmissionSlotFile::DEFAULT_TENANT_ID, 64 * 1024 * 1024));
        $boundRecord = $slotFile->readRecords()->getElements()[0];
        $this->assertSame(DriveAdmissionSlotFile::STATE_READING_BODY, $boundRecord->state);
        $this->assertSame(50000, $boundRecord->progressCheckpointBytes, 'the checkpoint is the child\'s read bytes at the bind');
        $this->setReadBytes(110, 50003);
        $this->assertNull($slotFile->admit(), 'within the first window the slot is held');
        $this->assertSame([], $slotFile->killedProcessIds);

        // one window later: six bytes (and their FastCGI record headers) instead of 30 × 64 KiB
        $this->rewriteRecord(0, $this->buildReadingRecord($admissionId, 110, 64 * 1024 * 1024, time() - 31, 50000));
        $this->setReadBytes(110, 50000 + 6 * 9);
        $this->assertNotNull($slotFile->admit(), 'not the declared length but the progress decides: ended after one window');
        $this->assertSame([110], $slotFile->killedProcessIds);
    }

    public function testABodyThatKeepsTheMinimumRateMovesItsCheckpointAndKeepsItsSlot(): void
    {
        $slotFile = new FakeKillDriveAdmissionSlotFile($this->directory . '/slots', 1, $this->directory . '/spool', 900, $this->directory . '/proc');
        $slotFile->initialize();
        $this->addMainPoolChild(113);
        $admissionId = (string)$slotFile->admit();
        $this->rewriteRecord(0, $this->buildReadingRecord($admissionId, 113, 64 * 1024 * 1024, time() - 31, 1000));
        $this->setReadBytes(113, 1000 + 31 * 70 * 1024);
        $this->assertNull($slotFile->admit(), '70 KiB/s: the slot is held');
        $this->assertSame([], $slotFile->killedProcessIds);
        $record = $slotFile->readRecords()->getElements()[0];
        $this->assertSame(1000 + 31 * 70 * 1024, $record->progressCheckpointBytes, 'the checkpoint moved to the progress made');
        $this->assertGreaterThanOrEqual(time() - 1, $record->progressCheckpointAt);

        // the next window: the client stops
        $this->rewriteRecord(0, $this->buildReadingRecord($admissionId, 113, 64 * 1024 * 1024, time() - 30, $record->progressCheckpointBytes));
        $this->assertNotNull($slotFile->admit());
        $this->assertSame([113], $slotFile->killedProcessIds, 'a burst earlier buys no time in a later window');
    }

    public function testAReusedPidIsNeverJudgedNorSignalledAndHoldsNoSlot(): void
    {
        $slotFile = new FakeKillDriveAdmissionSlotFile($this->directory . '/slots', 1, $this->directory . '/spool', 900, $this->directory . '/proc');
        $slotFile->initialize();
        $this->addMainPoolChild(120);
        $this->setReadBytes(120, 900000);
        $admissionId = (string)$slotFile->admit();
        $this->assertTrue($slotFile->bind($admissionId, 120, DriveAdmissionSlotFile::DEFAULT_TENANT_ID, 64 * 1024 * 1024));
        $this->assertSame(100120, $slotFile->readRecords()->getElements()[0]->processStartTime, 'the bind keeps the child\'s start time');

        // the child ended without its shutdown; FPM started a new child that got the same pid, with a fresh counter
        $record = $this->buildReadingRecord($admissionId, 120, 64 * 1024 * 1024, time() - 31, 900000);
        $this->rewriteRecord(0, $record);
        $this->setStartTime(120, 200000);
        $this->setReadBytes(120, 4000);
        $this->assertNotNull($slotFile->admit(), 'the stale record is freed: its child is gone');
        $this->assertSame([], $slotFile->killedProcessIds, 'the new process with the reused pid is never signalled');
    }

    public function testARecordWithoutAStartTimeIsNeverSignalledAndTheStartTimeIsParsedAfterTheName(): void
    {
        $slotFile = new FakeKillDriveAdmissionSlotFile($this->directory . '/slots', 1, $this->directory . '/spool', 900, $this->directory . '/proc');
        $slotFile->initialize();
        $this->addMainPoolChild(121);
        $admissionId = (string)$slotFile->admit();
        $record = $this->buildReadingRecord($admissionId, 121, 1000, time() - 31, 1000);
        $record->processStartTime = 0;
        $this->rewriteRecord(0, $record);
        $this->setReadBytes(121, 1000);
        $this->assertNull($slotFile->admit(), 'a record without a start time is never signalled');
        $this->assertSame([], $slotFile->killedProcessIds);
        $this->assertSame(121, $slotFile->readProcessStartTime(121) - 100000, 'field 22 after a name with spaces and parentheses');
    }

    public function testAChildWhoseProgressCannotBeReadIsEndedAfterTheWindow(): void
    {
        $slotFile = new FakeKillDriveAdmissionSlotFile($this->directory . '/slots', 1, $this->directory . '/spool', 900, $this->directory . '/proc');
        $slotFile->initialize();
        $this->addMainPoolChild(114);
        $admissionId = (string)$slotFile->admit();
        $this->rewriteRecord(0, $this->buildReadingRecord($admissionId, 114, 1000, time() - 31, 1000));
        $this->assertNotNull($slotFile->admit(), 'no /proc/<pid>/io: fail closed');
        $this->assertSame([114], $slotFile->killedProcessIds);
    }

    public function testABodyReadWholeLeavesTheProgressRule(): void
    {
        $slotFile = new FakeKillDriveAdmissionSlotFile($this->directory . '/slots', 1, $this->directory . '/spool', 900, $this->directory . '/proc');
        $slotFile->initialize();
        $this->addMainPoolChild(111);
        $admissionId = (string)$slotFile->admit();
        $slotFile->bind($admissionId, 111, DriveAdmissionSlotFile::DEFAULT_TENANT_ID, 100);
        $slotFile->markBodyRead($admissionId, 111);
        $this->rewriteRecord(0, DriveAdmissionSlotRecord::create(DriveAdmissionSlotFile::STATE_BOUND, 111, time() - 100, $admissionId, DriveAdmissionSlotFile::DEFAULT_TENANT_ID));
        $this->assertSame(DriveAdmissionSlotFile::STATE_BOUND, $slotFile->readRecords()->getElements()[0]->state);
        $this->assertNull($slotFile->admit(), 'a slow answer (a download) is never ended by the progress rule');
        $this->assertSame([], $slotFile->killedProcessIds);
    }

    public function testTheStartEmptiesTheSpoolBeforeItFreesTheSlots(): void
    {
        // a crashed container: its spool volume survived with orphans, its slot file with occupied records
        $slotFile = $this->createSlotFile(2);
        $slotFile->initialize();
        $this->addMainPoolChild(115);
        $slotFile->bind((string)$slotFile->admit(), 115);
        file_put_contents($this->directory . '/spool/phpORPHAN1', str_repeat('x', 1000));
        file_put_contents($this->directory . '/spool/phpORPHAN2', str_repeat('x', 1000));
        symlink('/etc/hosts', $this->directory . '/spool/phpLINK');
        $this->removeProcess(115);

        $restartedSlotFile = $this->createSlotFile(2);
        $restartedSlotFile->initialize();
        $this->assertSame(['.', '..'], scandir($this->directory . '/spool'), 'every orphan is gone before a slot is free');
        $this->assertFileExists('/etc/hosts', 'a link is removed, never followed');
        $this->assertSame(0, $restartedSlotFile->readRecords()->countOccupied());
    }

    public function testAStartWhoseSpoolCannotBeEmptiedRefusesAndLeavesTheSlotFile(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root deletes from a directory of mode 0500');
        }
        $slotFile = $this->createSlotFile(1);
        $slotFile->initialize();
        $this->addMainPoolChild(116);
        $slotFile->bind((string)$slotFile->admit(), 116);
        file_put_contents($this->directory . '/spool/phpORPHAN', str_repeat('x', 1000));
        chmod($this->directory . '/spool', 0500);
        try {
            $this->expectException(DriveAdmissionUnavailableException::class);
            $this->createSlotFile(1)->initialize();
        } finally {
            chmod($this->directory . '/spool', 0700);
            $this->assertSame(DriveAdmissionSlotFile::STATE_BOUND, $slotFile->readRecords()->getElements()[0]->state, 'no free slot was written');
            $this->assertFileExists($this->directory . '/spool/phpORPHAN');
        }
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

    /**
     * A record that did not reach the file is never answered as an admission or a bind: a failed or short write, a
     * failed flush or truncate throws DriveAdmissionUnavailableException (503), and one slot never admits twice
     */
    public function testAWriteThatFailsIsNeverAnsweredAsAnAdmissionOrABind(): void
    {
        foreach ([FailingWriteDriveAdmissionSlotFile::FAILURE_WRITE, FailingWriteDriveAdmissionSlotFile::FAILURE_SHORT_WRITE, FailingWriteDriveAdmissionSlotFile::FAILURE_FLUSH, FailingWriteDriveAdmissionSlotFile::FAILURE_TRUNCATE] as $failure) {
            $slotFile = new FailingWriteDriveAdmissionSlotFile($this->directory . '/slots', 1, $this->directory . '/spool', 900, $this->directory . '/proc');
            $slotFile->initialize();
            $slotFile->failWith($failure);
            $successfulAdmissions = 0;
            try {
                $slotFile->admit();
                $successfulAdmissions++;
            } catch (DriveAdmissionUnavailableException) {
            }
            $this->assertSame(0, $successfulAdmissions, $failure . ': the failed write is no admission');
            $slotFile->failWith(FailingWriteDriveAdmissionSlotFile::FAILURE_NONE);
            foreach ([1, 2] as $attempt) {
                if ($slotFile->admit() !== null) {
                    $successfulAdmissions++;
                }
            }
            $this->assertLessThanOrEqual(1, $successfulAdmissions, $failure . ': one slot admits once at most');
        }

        // the bind: admitted, then the write of the bind fails; the slot stays held (ADMITTED), nothing else gets it
        $slotFile = new FailingWriteDriveAdmissionSlotFile($this->directory . '/slots', 1, $this->directory . '/spool', 900, $this->directory . '/proc');
        $slotFile->initialize();
        $this->addMainPoolChild(131);
        $admissionId = (string)$slotFile->admit();
        $slotFile->failWith(FailingWriteDriveAdmissionSlotFile::FAILURE_SHORT_WRITE);
        try {
            $slotFile->bind($admissionId, 131);
            $this->fail('a bind whose record was cut short must throw');
        } catch (DriveAdmissionUnavailableException) {
        }
        $slotFile->failWith(FailingWriteDriveAdmissionSlotFile::FAILURE_NONE);
        $this->assertNull($slotFile->admit(), 'the slot is not free: no second admission');
        $this->assertSame(1, $slotFile->readRecords()->countOccupied());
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
        $this->setStartTime($processId, 100000 + $processId);
        foreach ($openPaths as $descriptor => $openPath) {
            symlink((string)realpath($openPath), $this->directory . '/proc/' . $processId . '/fd/' . ($descriptor + 3));
        }
    }

    protected function removeProcess(int $processId): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory . '/proc/' . $processId));
    }

    protected function buildReadingRecord(string $admissionId, int $processId, int $declaredBodyLength, int $checkpointAt, int $checkpointBytes): DriveAdmissionSlotRecord
    {
        $record = DriveAdmissionSlotRecord::create(DriveAdmissionSlotFile::STATE_READING_BODY, $processId, time() - 100, $admissionId, DriveAdmissionSlotFile::DEFAULT_TENANT_ID);
        $record->declaredBodyLength = $declaredBodyLength;
        $record->progressCheckpointAt = $checkpointAt;
        $record->progressCheckpointBytes = $checkpointBytes;
        $record->processStartTime = 100000 + $processId;
        return $record;
    }

    /** Field 22 (start time) of a fake `/proc/<pid>/stat`; the name holds a space and parentheses, as FPM's may */
    protected function setStartTime(int $processId, int $startTime): void
    {
        $fieldsAfterName = array_fill(0, 30, '0');
        $fieldsAfterName[0] = 'S';
        $fieldsAfterName[19] = (string)$startTime;
        file_put_contents($this->directory . '/proc/' . $processId . '/stat', $processId . ' (php-fpm: (www)) ' . implode(' ', $fieldsAfterName) . "\n");
    }

    /** The `rchar` of a fake `/proc/<pid>/io` */
    protected function setReadBytes(int $processId, int $readBytes): void
    {
        file_put_contents($this->directory . '/proc/' . $processId . '/io', "rchar: {$readBytes}\nwchar: 0\nsyscr: 1\n");
    }

    protected function rewriteRecord(int $slotIndex, DriveAdmissionSlotRecord $record): void
    {
        $contents = (string)file_get_contents($this->directory . '/slots');
        $contents = substr_replace($contents, DriveAdmissionSlotFile::packRecord($record), $slotIndex * DriveAdmissionSlotFile::RECORD_BYTES, DriveAdmissionSlotFile::RECORD_BYTES);
        file_put_contents($this->directory . '/slots', $contents);
    }
}
