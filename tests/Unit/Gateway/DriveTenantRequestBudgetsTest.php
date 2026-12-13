<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Gateway;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantLimits;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveGatewayAdmission;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveGatewayAdmissionResult;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveTenantRequestRate;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use DDD\Tests\CloudDriveServer\Support\GatewayEmulationTestRouter;
use PHPUnit\Framework\TestCase;

/**
 * The request budgets of a tenant (docs/operations.md › Tenants › Limits): preview reads and background calls draw from
 * budgets of their own, never from the interactive one, and a request counts once, only when it is admitted (a slot
 * refusal the caller retries, or a rate refusal, gives its count back; nginx asks the admission once per request).
 */
class DriveTenantRequestBudgetsTest extends TestCase
{
    protected const int INTERACTIVE_REQUESTS_PER_MINUTE = 20;

    protected TenantFileFixture $tenantFileFixture;

    protected string $slotDirectory;

    protected string $tenantId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->slotDirectory = sys_get_temp_dir() . '/drive-budget-test-' . bin2hex(random_bytes(4));
        mkdir($this->slotDirectory, 0700, true);
        $this->freeAllSlots();
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantId = 'tenant-q' . bin2hex(random_bytes(3));
        $this->tenantFileFixture->addTenant($this->tenantId);
        $this->tenantFileFixture->entriesById[$this->tenantId]['limits'] = ['requestsPerMinute' => self::INTERACTIVE_REQUESTS_PER_MINUTE];
        $this->tenantFileFixture->entriesById[$this->tenantId]['shares']['web'] = ['reserved' => 0, 'burst' => 2];
        $this->tenantFileFixture->install();
    }

    protected function tearDown(): void
    {
        $this->tenantFileFixture->uninstall();
        exec('rm -rf ' . escapeshellarg($this->slotDirectory));
        parent::tearDown();
    }

    /**
     * The field case: a drive screen's 200 tiles (E3 issue and delivery of each, as `preview`) and a wave of background
     * calls in the same minute leave the whole interactive budget to the person's and the agents' interactive calls
     */
    public function testPreviewReadsAndBackgroundCallsDoNotRefuseInteractiveCalls(): void
    {
        $this->requireApcu();
        $minuteAtStart = intdiv(time(), 60);
        for ($tile = 0; $tile < 200; $tile++) {
            $this->assertAdmitted($this->admitAndFinish($this->buildServerParameters('/api/drive/deliveries', 'preview')), 'E3 of tile ' . $tile);
            $this->assertAdmitted($this->admitAndFinish($this->buildServerParameters('/drive-content/deliveries?token=t' . $tile, 'preview', true)), 'delivery of tile ' . $tile);
        }
        for ($backgroundCall = 0; $backgroundCall < self::INTERACTIVE_REQUESTS_PER_MINUTE; $backgroundCall++) {
            $this->assertAdmitted($this->admitAndFinish($this->buildServerParameters('/api/drive/nodes', 'background')), 'background call ' . $backgroundCall);
        }
        $interactiveResults = [];
        for ($interactiveCall = 0; $interactiveCall <= self::INTERACTIVE_REQUESTS_PER_MINUTE; $interactiveCall++) {
            $interactiveResults[] = $this->admitAndFinish($this->buildServerParameters('/api/drive/nodes', $interactiveCall % 2 === 0 ? 'interactive' : null));
        }
        if (intdiv(time(), 60) !== $minuteAtStart) {
            $this->markTestSkipped('the minute turned during the requests');
        }
        for ($interactiveCall = 0; $interactiveCall < self::INTERACTIVE_REQUESTS_PER_MINUTE; $interactiveCall++) {
            $this->assertAdmitted($interactiveResults[$interactiveCall], 'interactive call ' . $interactiveCall);
        }
        $this->assertSame(DriveGatewayAdmission::REFUSAL_REQUEST_RATE, $interactiveResults[self::INTERACTIVE_REQUESTS_PER_MINUTE]->refusal, 'the interactive budget itself still holds');
        $this->assertSame(400, DriveTenantRequestRate::findCountOfMinute($this->tenantId, DriveTenantRequestRate::BUDGET_PREVIEW));
        $this->assertSame(self::INTERACTIVE_REQUESTS_PER_MINUTE, DriveTenantRequestRate::findCountOfMinute($this->tenantId, DriveTenantRequestRate::BUDGET_BACKGROUND));
        $this->assertSame(self::INTERACTIVE_REQUESTS_PER_MINUTE, DriveTenantRequestRate::findCountOfMinute($this->tenantId, DriveTenantRequestRate::BUDGET_INTERACTIVE), 'a rate refusal is not counted');
    }

    /** A slot refusal the caller retries is counted once: only the admitted attempt uses the budget */
    public function testASlotRefusalGivesItsCountBack(): void
    {
        $this->requireApcu();
        $minuteAtStart = intdiv(time(), 60);
        $serverParameters = $this->buildServerParameters('/api/drive/nodes', null);
        $this->assertAdmitted(DriveGatewayAdmission::admitRequest($serverParameters), 'first slot of the burst');
        $this->assertAdmitted(DriveGatewayAdmission::admitRequest($serverParameters), 'second slot of the burst');
        for ($retry = 0; $retry < 10; $retry++) {
            $this->assertSame(DriveGatewayAdmission::REFUSAL_NO_SLOT, DriveGatewayAdmission::admitRequest($serverParameters)->refusal, 'the burst of 2 is held');
        }
        $this->freeAllSlots();
        $this->assertAdmitted(DriveGatewayAdmission::admitRequest($serverParameters), 'the retry after a slot is free');
        if (intdiv(time(), 60) !== $minuteAtStart) {
            $this->markTestSkipped('the minute turned during the requests');
        }
        $this->assertSame(3, DriveTenantRequestRate::findCountOfMinute($this->tenantId, DriveTenantRequestRate::BUDGET_INTERACTIVE), 'three admitted requests, ten refused attempts not counted');
    }

    /**
     * nginx asks the admission once per client request: `auth_request` only in the four client locations, none in the
     * front controller (reached by an internal redirect) or the refusal location
     */
    public function testNginxAsksTheAdmissionOncePerRequest(): void
    {
        $nginxConfiguration = (string)file_get_contents(dirname(__DIR__, 3) . '/docker/nginx.conf');
        $this->assertSame(4, preg_match_all('/^\s*auth_request \/internal\/drive-admit(-delivery)?;/m', $nginxConfiguration));
        foreach (['location = /index.php {', 'location @drive_refused {', 'location = /internal/drive-admit {', 'location = /internal/drive-admit-delivery {'] as $locationStart) {
            $locationBlock = $this->findLocationBlock($nginxConfiguration, $locationStart);
            $this->assertStringNotContainsString('auth_request ', $locationBlock, $locationStart);
        }
    }

    /**
     * The issue E3 of a preview runs on the preview lane like its read: nginx admits `POST /api/drive/deliveries`
     * against the slot file of the call's lane and passes it to that lane's pool, so a page of tiles never waits for
     * (or is refused) a main slot for its issues; without `preview` it stays on the main lane
     */
    public function testTheIssueOfAPreviewRunsOnThePreviewLane(): void
    {
        $nginxConfiguration = (string)file_get_contents(dirname(__DIR__, 3) . '/docker/nginx.conf');
        $issueBlock = $this->findLocationBlock($nginxConfiguration, 'location = /api/drive/deliveries {');
        foreach ([
            'auth_request /internal/drive-admit-delivery;',
            'fastcgi_pass $drive_delivery_upstream;',
            'fastcgi_param DRIVE_SLOT_FILE $drive_delivery_slot_file;',
            'fastcgi_param DRIVE_SLOT_COUNT $drive_delivery_slot_count;',
            'fastcgi_param DRIVE_SLOT_LANE $drive_delivery_lane;',
            'fastcgi_param DRIVE_GATEWAY 1;',
            'error_page 403 = @drive_refused;',
        ] as $expectedLine) {
            $this->assertStringContainsString($expectedLine, $issueBlock);
        }
        // the issue's lane comes from the header (the read's from its path first, DriveDeliveryPreviewLanePathTest)
        $this->assertStringContainsString('map $http_x_drive_call_class $drive_delivery_header_lane { ~*^\s*preview\s*$ preview; default main; }', $nginxConfiguration);
        $this->assertSame(DriveAdmissionSlotFile::LANE_PREVIEW, GatewayEmulationTestRouter::findLaneOfRequest(['REQUEST_URI' => '/api/drive/deliveries', 'HTTP_X_DRIVE_CALL_CLASS' => 'preview']));
        $this->assertSame(DriveAdmissionSlotFile::LANE_MAIN, GatewayEmulationTestRouter::findLaneOfRequest(['REQUEST_URI' => '/api/drive/deliveries']));
        $this->assertSame(DriveAdmissionSlotFile::LANE_MAIN, GatewayEmulationTestRouter::findLaneOfRequest(['REQUEST_URI' => '/api/drive/system/blobs/1/deliveries', 'HTTP_X_DRIVE_CALL_CLASS' => 'preview']));
    }

    public function testTheBudgetOfARequest(): void
    {
        $previewLane = [DriveAdmissionSlotFile::LANE_PARAMETER => DriveAdmissionSlotFile::LANE_PREVIEW];
        $this->assertSame(DriveTenantRequestRate::BUDGET_PREVIEW, DriveTenantRequestRate::findBudgetOfServerParameters($previewLane + ['REQUEST_URI' => '/drive-content/deliveries?token=x']));
        $this->assertSame(DriveTenantRequestRate::BUDGET_PREVIEW, DriveTenantRequestRate::findBudgetOfServerParameters(['REQUEST_URI' => '/api/drive/deliveries', 'HTTP_X_DRIVE_CALL_CLASS' => ' Preview ']));
        $this->assertSame(DriveTenantRequestRate::BUDGET_INTERACTIVE, DriveTenantRequestRate::findBudgetOfServerParameters(['REQUEST_URI' => '/api/drive/nodes', 'HTTP_X_DRIVE_CALL_CLASS' => 'preview']), 'preview elsewhere is interactive');
        $this->assertSame(DriveTenantRequestRate::BUDGET_INTERACTIVE, DriveTenantRequestRate::findBudgetOfServerParameters(['REQUEST_URI' => '/drive-content/deliveries?token=x']), 'a delivery of the main lane');
        $this->assertSame(DriveTenantRequestRate::BUDGET_BACKGROUND, DriveTenantRequestRate::findBudgetOfServerParameters(['REQUEST_URI' => '/drive-content/workingCopies/blobs/1/content', 'HTTP_X_DRIVE_CALL_CLASS' => 'background']));
        $this->assertSame(DriveTenantRequestRate::BUDGET_INTERACTIVE, DriveTenantRequestRate::findBudgetOfServerParameters(['REQUEST_URI' => '/api/drive/nodes']));
    }

    public function testTheDefaultsOfTheBudgets(): void
    {
        $this->assertNull(DriveTenantRequestRate::findRequestsPerMinuteOfBudget(null, DriveTenantRequestRate::BUDGET_PREVIEW));
        $unlimited = new DriveTenantLimits();
        foreach ([DriveTenantRequestRate::BUDGET_INTERACTIVE, DriveTenantRequestRate::BUDGET_BACKGROUND, DriveTenantRequestRate::BUDGET_PREVIEW] as $budget) {
            $this->assertNull(DriveTenantRequestRate::findRequestsPerMinuteOfBudget($unlimited, $budget), $budget);
        }
        $interactiveOnly = new DriveTenantLimits(requestsPerMinute: 1200);
        $this->assertSame(1200, DriveTenantRequestRate::findRequestsPerMinuteOfBudget($interactiveOnly, DriveTenantRequestRate::BUDGET_INTERACTIVE));
        $this->assertSame(1200, DriveTenantRequestRate::findRequestsPerMinuteOfBudget($interactiveOnly, DriveTenantRequestRate::BUDGET_BACKGROUND));
        $this->assertSame(DriveTenantRequestRate::DEFAULT_PREVIEW_REQUESTS_PER_MINUTE, DriveTenantRequestRate::findRequestsPerMinuteOfBudget($interactiveOnly, DriveTenantRequestRate::BUDGET_PREVIEW));
        $this->assertSame(9000, DriveTenantRequestRate::findRequestsPerMinuteOfBudget(new DriveTenantLimits(requestsPerMinute: 9000), DriveTenantRequestRate::BUDGET_PREVIEW), 'never below the interactive budget');
        $explicit = new DriveTenantLimits(requestsPerMinute: 1200, backgroundRequestsPerMinute: 3000, previewRequestsPerMinute: 800);
        $this->assertSame(3000, DriveTenantRequestRate::findRequestsPerMinuteOfBudget($explicit, DriveTenantRequestRate::BUDGET_BACKGROUND));
        $this->assertSame(800, DriveTenantRequestRate::findRequestsPerMinuteOfBudget($explicit, DriveTenantRequestRate::BUDGET_PREVIEW), 'an explicit value wins');
    }

    public function testTheTenantFileTakesTheNewLimits(): void
    {
        $this->tenantFileFixture->entriesById[$this->tenantId]['limits'] = ['requestsPerMinute' => 1200, 'backgroundRequestsPerMinute' => 2400, 'previewRequestsPerMinute' => 6000];
        $this->tenantFileFixture->install();
        $driveTenantLimits = DriveTenantRegistryLoader::getCurrentRegistry()?->findServedTenant($this->tenantId)?->limits;
        $this->assertNotNull($driveTenantLimits);
        $this->assertSame(2400, $driveTenantLimits->backgroundRequestsPerMinute);
        $this->assertSame(6000, $driveTenantLimits->previewRequestsPerMinute);
    }

    protected function requireApcu(): void
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            $this->markTestSkipped('the request budgets are counted in APCu (apc.enable_cli=1)');
        }
    }

    /** One admission, then its slot freed again as when the request ends */
    protected function admitAndFinish(array $serverParameters): DriveGatewayAdmissionResult
    {
        $driveGatewayAdmissionResult = DriveGatewayAdmission::admitRequest($serverParameters);
        $this->freeAllSlots();
        return $driveGatewayAdmissionResult;
    }

    protected function freeAllSlots(): void
    {
        (new DriveAdmissionSlotFile($this->slotDirectory . '/slots', 4, null))->initialize();
        (new DriveAdmissionSlotFile($this->slotDirectory . '/preview-slots', 64, null, lane: DriveAdmissionSlotFile::LANE_PREVIEW))->initialize();
    }

    protected function assertAdmitted(DriveGatewayAdmissionResult $driveGatewayAdmissionResult, string $message): void
    {
        $this->assertSame(200, $driveGatewayAdmissionResult->statusCode, $message . ' (refusal ' . var_export($driveGatewayAdmissionResult->refusal, true) . ')');
    }

    /** @return array<string, string> the FastCGI parameters of the admission subrequest, as the shipped nginx sets them */
    protected function buildServerParameters(string $requestUri, ?string $callClass, bool $isPreviewLane = false): array
    {
        $serverParameters = [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->tenantFileFixture->credentialsById[$this->tenantId],
            'REQUEST_URI' => $requestUri,
            DriveAdmissionSlotFile::SLOT_FILE_PARAMETER => $this->slotDirectory . ($isPreviewLane ? '/preview-slots' : '/slots'),
            DriveAdmissionSlotFile::SLOT_COUNT_PARAMETER => $isPreviewLane ? '64' : '4',
        ];
        if ($isPreviewLane) {
            $serverParameters[DriveAdmissionSlotFile::LANE_PARAMETER] = DriveAdmissionSlotFile::LANE_PREVIEW;
        }
        if ($callClass !== null) {
            $serverParameters['HTTP_X_DRIVE_CALL_CLASS'] = $callClass;
        }
        return $serverParameters;
    }

    protected function findLocationBlock(string $nginxConfiguration, string $locationStart): string
    {
        $start = strpos($nginxConfiguration, $locationStart);
        $this->assertNotFalse($start, $locationStart);
        $depth = 0;
        for ($position = $start; $position < strlen($nginxConfiguration); $position++) {
            if ($nginxConfiguration[$position] === '{') {
                $depth++;
            } elseif ($nginxConfiguration[$position] === '}' && --$depth === 0) {
                return substr($nginxConfiguration, $start, $position - $start + 1);
            }
        }
        $this->fail('unclosed location ' . $locationStart);
    }
}
