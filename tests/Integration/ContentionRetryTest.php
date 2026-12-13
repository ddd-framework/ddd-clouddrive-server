<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveTransactionsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveDatabaseContentionException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PDOException;
use RuntimeException;

/**
 * The bounded retry of a write that loses a deadlock or a serialization conflict
 * ({@see DriveTransactionsService::runRetryingOnContention()}): a lost try is rolled back to its savepoint (its rows
 * are gone, the transaction stays usable), the work runs again, and after the last lost try the answer is 503
 * `DATABASE_CONTENTION`, never the database's error.
 */
class ContentionRetryTest extends ServerApiTestCase
{
    protected int $triesSoFar = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->triesSoFar = 0;
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('CREATE TEMPORARY TABLE IF NOT EXISTS "contention_probe" ("tryNumber" INT NOT NULL)');
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('DELETE FROM "contention_probe"');
    }

    public function testALostTryIsRolledBackToItsSavepointAndTheWorkRunsAgainInTheOpenTransaction(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        try {
            $answer = $this->getDriveTransactionsService()->runRetryingOnContention($this->writeProbeRowAndLoseTheFirstTries(...), 2);
            $this->assertSame('written on try 3', $answer);
            $this->assertTrue($connection->isTransactionActive(), 'the request transaction stays open and usable');
            $this->assertSame([3], array_map('intval', $connection->fetchFirstColumn('SELECT "tryNumber" FROM "contention_probe"')), 'only the try that won left its row');
        } finally {
            $connection->rollBack();
        }
    }

    public function testWithoutAnOpenTransactionEachTryRunsInATransactionOfItsOwn(): void
    {
        $answer = $this->getDriveTransactionsService()->runRetryingOnContention($this->writeProbeRowAndLoseTheFirstTries(...), 1);
        $this->assertSame('written on try 2', $answer);
        $this->assertSame([2], array_map('intval', EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn('SELECT "tryNumber" FROM "contention_probe"')));
    }

    public function testAWorkThatLosesEveryTryAnswers503DatabaseContentionAfterThreeTries(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        try {
            $this->getDriveTransactionsService()->runRetryingOnContention($this->writeProbeRowAndLoseTheFirstTries(...), 99);
            $this->fail('a work that loses every try is refused');
        } catch (DriveDatabaseContentionException $driveDatabaseContentionException) {
            $this->assertSame(503, $driveDatabaseContentionException->getCode());
            $this->assertSame(DriveReasonCodes::DATABASE_CONTENTION, $driveDatabaseContentionException->reasonCode);
            $this->assertInstanceOf(DeadlockException::class, $driveDatabaseContentionException->getPrevious());
            $this->assertSame(DriveTransactionsService::MAX_CONTENTION_ATTEMPTS, $this->triesSoFar);
        } finally {
            $connection->rollBack();
        }
    }

    public function testAnyOtherFailureIsNotRetried(): void
    {
        try {
            $this->getDriveTransactionsService()->runRetryingOnContention($this->failWithoutContention(...));
            $this->fail('the failure surfaces');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('not a contention', $runtimeException->getMessage());
            $this->assertSame(1, $this->triesSoFar);
        }
    }

    public function testContentionFailuresOfBothDatabasesAreRecognisedAlsoWhenWrapped(): void
    {
        $this->assertTrue(DriveTransactionsService::isContentionFailure(static::buildDeadlockException('40P01')));
        $this->assertTrue(DriveTransactionsService::isContentionFailure(new RuntimeException('wrapped', 0, static::buildDeadlockException('40001'))));
        $this->assertTrue(DriveTransactionsService::isContentionFailure(new LockWaitTimeoutException(PdoDriverException::new(static::buildPdoException('HY000', 1205)), null)));
        $serializationFailure = static::buildPdoException('40001', 7);
        $this->assertTrue(DriveTransactionsService::isContentionFailure($serializationFailure));
        $this->assertFalse(DriveTransactionsService::isContentionFailure(static::buildPdoException('23505', 7)));
        $this->assertFalse(DriveTransactionsService::isContentionFailure(new RuntimeException('no database')));
    }

    /** Writes a row with the try's number, then loses with a deadlock while `$lostTryCount` tries have not passed */
    public function writeProbeRowAndLoseTheFirstTries(int $lostTryCount): string
    {
        $this->triesSoFar++;
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('INSERT INTO "contention_probe" ("tryNumber") VALUES (?)', [$this->triesSoFar]);
        if ($this->triesSoFar <= $lostTryCount) {
            throw static::buildDeadlockException('40P01');
        }
        return 'written on try ' . $this->triesSoFar;
    }

    public function failWithoutContention(): void
    {
        $this->triesSoFar++;
        throw new RuntimeException('not a contention');
    }

    protected static function buildDeadlockException(string $sqlState): DeadlockException
    {
        return new DeadlockException(PdoDriverException::new(static::buildPdoException($sqlState, 7)), null);
    }

    protected static function buildPdoException(string $sqlState, int $driverCode): PDOException
    {
        $pdoException = new PDOException('SQLSTATE[' . $sqlState . ']: simulated');
        $pdoException->errorInfo = [$sqlState, $driverCode, 'simulated'];
        return $pdoException;
    }

    protected function getDriveTransactionsService(): DriveTransactionsService
    {
        /** @var DriveTransactionsService $driveTransactionsService */
        $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
        return $driveTransactionsService;
    }
}
