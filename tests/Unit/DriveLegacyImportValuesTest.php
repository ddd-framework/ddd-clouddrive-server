<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacyExportBundle;
use DDD\Domain\CloudDrive\Services\Server\DriveLegacyImportService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * The import reads booleans and counts as any driver or pooler hands them back (`true`, `1`, `'1'`, `'t'`): a host
 * export and the service's own reads never depend on PDO returning a PHP boolean.
 */
class TestDriveLegacyImportService extends DriveLegacyImportService
{
    public function isMarkerPresent(Connection $connection, DriveLegacyExportBundle $driveLegacyExportBundle): bool
    {
        return $this->isMarkerOfBundlePresent($connection, $driveLegacyExportBundle);
    }
}

class DriveLegacyImportValuesTest extends TestCase
{
    public function testBooleanColumnsInEveryDriverForm(): void
    {
        foreach ([true, 1, '1', 't', 'T', 'true', 'TRUE'] as $trueValue) {
            $this->assertTrue(DriveLegacyImportService::readBoolean($trueValue), var_export($trueValue, true));
        }
        foreach ([false, 0, '0', 'f', 'false', null, ''] as $falseValue) {
            $this->assertFalse(DriveLegacyImportService::readBoolean($falseValue), var_export($falseValue, true));
        }
    }

    public function testMarkerCheckReadsACountNotABoolean(): void
    {
        $driveLegacyExportBundle = new DriveLegacyExportBundle();
        $driveLegacyExportBundle->sha256 = str_repeat('a', 64);
        $driveLegacyImportService = new TestDriveLegacyImportService();
        foreach ([[1, true], ['1', true], [2, true], [0, false], ['0', false], [false, false]] as [$answer, $isPresent]) {
            $connection = $this->createMock(Connection::class);
            $connection->method('fetchOne')->willReturn($answer);
            $this->assertSame($isPresent, $driveLegacyImportService->isMarkerPresent($connection, $driveLegacyExportBundle), var_export($answer, true));
        }
    }
}
