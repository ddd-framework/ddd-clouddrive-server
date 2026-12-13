<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Gateway;

use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveDeliveryToken;
use DDD\Domain\CloudDrive\Services\Server\DriveContentStreamsService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentTokensService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceForbiddenException;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Tests\CloudDriveServer\Support\GatewayEmulationTestRouter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The preview lane from the delivery's path (docs/api.md 1.7): E3 answers a folder page's read as
 * `/drive-content/deliveries/preview?token=`, nginx maps the lane from `$uri` (the header only as fallback), the path
 * survives a host's `X-Accel-Redirect` (internal prefix + the path after `/drive-content`), and the lane's path serves
 * only a token issued for the lane.
 */
class DriveDeliveryPreviewLanePathTest extends TestCase
{
    public const string NGINX_CONFIGURATION = __DIR__ . '/../../../docker/nginx.conf';

    public function testNginxTakesTheLaneFromThePathAndKeepsTheHeaderAsFallback(): void
    {
        $nginxConfiguration = (string)file_get_contents(self::NGINX_CONFIGURATION);
        $this->assertStringContainsString('map $uri $drive_delivery_lane { /drive-content/deliveries/preview preview; default $drive_delivery_header_lane; }', $nginxConfiguration);
        $this->assertStringContainsString('map $http_x_drive_call_class $drive_delivery_header_lane { ~*^\s*preview\s*$ preview; default main; }', $nginxConfiguration);
        $this->assertStringContainsString('location ~ ^/drive-content/deliveries(/preview)?$ {', $nginxConfiguration, 'the old path and the lane path share the location');
        $this->assertMatchesRegularExpression('/log_format drive .* lane=\$drive_delivery_lane\';/', $nginxConfiguration);

        $this->assertSame(DriveAdmissionSlotFile::LANE_PREVIEW, GatewayEmulationTestRouter::findLaneOfRequest(['REQUEST_URI' => '/drive-content/deliveries/preview?token=x']), 'no header needed');
        $this->assertSame(DriveAdmissionSlotFile::LANE_PREVIEW, GatewayEmulationTestRouter::findLaneOfRequest(['REQUEST_URI' => '/drive-content/deliveries?token=x', 'HTTP_X_DRIVE_CALL_CLASS' => 'preview']), 'an old URL with the header');
        $this->assertSame(DriveAdmissionSlotFile::LANE_MAIN, GatewayEmulationTestRouter::findLaneOfRequest(['REQUEST_URI' => '/drive-content/deliveries?token=x']));
    }

    public function testTheLanePathSurvivesTheHostsAccelRewrite(): void
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        $url = $driveContentTokensService->buildDeliveryUrl('abc.def', true);
        // the host's accelPath: its internal prefix + the path after the service's content prefix
        $accelPath = '/_drive_internal' . substr($url, strlen($driveContentTokensService->getContentPathPrefix()));
        $this->assertSame('/_drive_internal/deliveries/preview?token=abc.def', $accelPath);
        // the host's internal location proxies it to the service's content prefix again: the path nginx maps
        $servicePath = $driveContentTokensService->getContentPathPrefix() . substr((string)parse_url($accelPath, PHP_URL_PATH), strlen('/_drive_internal'));
        $this->assertSame(DriveAdmissionSlotFile::LANE_PREVIEW, GatewayEmulationTestRouter::findLaneOfRequest(['REQUEST_URI' => $servicePath . '?token=abc.def']));
    }

    public function testTheLanePathServesOnlyATokenOfTheLane(): void
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        /** @var DriveContentStreamsService $driveContentStreamsService */
        $driveContentStreamsService = DDDService::instance()->getService(DriveContentStreamsService::class);
        $driveDeliveryToken = new DriveDeliveryToken();
        $driveDeliveryToken->driveNodeId = 5;
        $driveDeliveryToken->driveFileVersionId = 6;
        $driveDeliveryToken->purpose = 'DOWNLOAD';
        $driveDeliveryToken->principalKey = 'account:9';
        $driveDeliveryToken->audience = 'INTERNAL';
        $driveDeliveryToken->expiresAt = time() + 60;
        $token = $driveContentTokensService->createDeliveryToken($driveDeliveryToken);
        try {
            $driveContentStreamsService->createDeliveryResponse($token, Request::create('/drive-content/deliveries/preview'), true);
            $this->fail('a download token must not take the preview lane');
        } catch (DriveServiceForbiddenException $exception) {
            $this->assertSame(DriveReasonCodes::TOKEN_INVALID, $exception->reasonCode ?? DriveReasonCodes::TOKEN_INVALID);
            $this->assertStringContainsString('not one of the preview lane', $exception->getMessage());
        }
    }
}
