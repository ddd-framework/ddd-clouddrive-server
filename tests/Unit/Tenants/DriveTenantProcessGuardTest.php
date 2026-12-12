<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Libs\Config;
use DDD\Presentation\Api\Server\CloudDrive\DriveProbesController;
use DDD\Symfony\Commands\CloudDrive\DriveTenantCommandSubscriber;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * A multi-tenant process whose configuration is incomplete (here: requireActiveScope off) reaches no database: its
 * commands are refused, /readyz is not ready and asks no database (I6, review finding).
 */
class DriveTenantProcessGuardTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a');
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
        Config::resetSettingOverridesForTest();
    }

    public function testCommandsAreRefusedWithoutRequireActiveScope(): void
    {
        $this->tenantFileFixture->installMultiTenantProcess();
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, false);
        $this->assertSame(DriveTenantCommandSubscriber::EXIT_REFUSED, $this->runThroughSubscriber('app:db:read'));
        $this->assertSame(DriveTenantCommandSubscriber::EXIT_REFUSED, $this->runThroughSubscriber('messenger:consume'));
        $this->assertSame(Command::SUCCESS, $this->runThroughSubscriber('cache:clear'), 'no database command runs');
    }

    public function testReadinessWithoutAnyDatabase(): void
    {
        $this->tenantFileFixture->installMultiTenantProcess();
        $this->assertSame(Response::HTTP_OK, $this->createProbesController()->getReadiness()->getStatusCode());
        Config::overrideSettingForTest(EntityManagerFactory::REQUIRE_ACTIVE_SCOPE_SETTING, false);
        $this->tenantFileFixture->install();
        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->createProbesController()->getReadiness()->getStatusCode());
    }

    protected function createProbesController(): DriveProbesController
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/readyz'));
        return new DriveProbesController($requestStack);
    }

    protected function runThroughSubscriber(string $commandName): int
    {
        $command = new Command($commandName);
        $command->setCode(static fn (): int => Command::SUCCESS);
        $input = new ArrayInput([]);
        $output = new BufferedOutput();
        (new DriveTenantCommandSubscriber())->onConsoleCommand(new ConsoleCommandEvent($command, $input, $output));
        return $command->run($input, $output);
    }
}
