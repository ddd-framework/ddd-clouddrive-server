<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveGatewayAdmission;

/**
 * The shipped nginx gateway (docker/nginx.conf), emulated in the router of {@see MultiWorkerTestServer}: the lane of a
 * request as nginx's maps choose it (GET /drive-content/deliveries and its issue POST /api/drive/deliveries with
 * `X-Drive-Call-Class: preview` → the preview lane, else the main lane), the admission of the `admit` pool ({@see DriveGatewayAdmission::admitRequest()}) on the
 * lane's slot file in `$gatewayDirectory`, the refusal as `@drive_refused` answers it, else the FastCGI parameters of
 * the serving location in `$_SERVER` (the application binds the admission to its worker).
 */
class GatewayEmulationTestRouter
{
    public const string MAIN_SLOT_FILE_NAME = 'slots';

    public const string PREVIEW_SLOT_FILE_NAME = 'preview-slots';

    /** The slot counts of the shipped configuration */
    public const int MAIN_SLOT_COUNT = 14;

    public const int PREVIEW_SLOT_COUNT = DriveAdmissionSlotFile::DEFAULT_PREVIEW_SLOT_COUNT;

    /** Writes free slot files of both lanes into `$gatewayDirectory` (the entrypoint's `--init`) */
    public static function initializeSlotFiles(string $gatewayDirectory): void
    {
        static::createSlotFile($gatewayDirectory, DriveAdmissionSlotFile::LANE_MAIN)->initialize();
        static::createSlotFile($gatewayDirectory, DriveAdmissionSlotFile::LANE_PREVIEW)->initialize();
    }

    /** The slot file of `$lane` in `$gatewayDirectory`, as the admission reads it */
    public static function createSlotFile(string $gatewayDirectory, string $lane): DriveAdmissionSlotFile
    {
        return DriveAdmissionSlotFile::fromServerParameters(static::buildLaneParameters($gatewayDirectory, $lane));
    }

    /** @return array<string, string> the FastCGI parameters nginx passes for `$lane` (internal helper) */
    public static function buildLaneParameters(string $gatewayDirectory, string $lane): array
    {
        $isPreviewLane = $lane === DriveAdmissionSlotFile::LANE_PREVIEW;
        return [
            DriveAdmissionSlotFile::SLOT_FILE_PARAMETER => rtrim($gatewayDirectory, '/') . '/' . ($isPreviewLane ? self::PREVIEW_SLOT_FILE_NAME : self::MAIN_SLOT_FILE_NAME),
            DriveAdmissionSlotFile::SLOT_COUNT_PARAMETER => (string)($isPreviewLane ? self::PREVIEW_SLOT_COUNT : self::MAIN_SLOT_COUNT),
            DriveAdmissionSlotFile::LANE_PARAMETER => $lane,
            DriveAdmissionSlotFile::RESERVED_INTERACTIVE_PARAMETER => '3',
            DriveAdmissionSlotFile::RESERVED_BACKGROUND_PARAMETER => '3',
        ];
    }

    /** The lane nginx chooses for the request of `$serverParameters` */
    public static function findLaneOfRequest(array $serverParameters): string
    {
        $requestPath = (string)parse_url((string)($serverParameters['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $callClassHeader = strtolower(trim((string)($serverParameters['HTTP_X_DRIVE_CALL_CLASS'] ?? '')));
        if ($requestPath === '/drive-content/deliveries/preview') {
            return DriveAdmissionSlotFile::LANE_PREVIEW;
        }
        return in_array($requestPath, ['/drive-content/deliveries', '/api/drive/deliveries'], true) && $callClassHeader === DriveAdmissionSlotFile::CALL_CLASS_PREVIEW
            ? DriveAdmissionSlotFile::LANE_PREVIEW
            : DriveAdmissionSlotFile::LANE_MAIN;
    }

    /**
     * Admits the current request (true: `$_SERVER` carries the serving location's parameters, the application runs) or
     * answers its refusal (false: the router returns)
     */
    public static function admitOrAnswer(string $gatewayDirectory): bool
    {
        if (in_array(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), ['/healthz', '/readyz'], true)) {
            return true;
        }
        $laneParameters = static::buildLaneParameters($gatewayDirectory, static::findLaneOfRequest($_SERVER));
        $driveGatewayAdmissionResult = DriveGatewayAdmission::admitRequest($laneParameters + $_SERVER);
        if ($driveGatewayAdmissionResult->admissionId === null) {
            header('Content-Type: application/json');
            $isNoSlot = $driveGatewayAdmissionResult->refusal === DriveGatewayAdmission::REFUSAL_NO_SLOT;
            if ($isNoSlot) {
                header('Retry-After: 1');
                header('X-Drive-Refusal: slots');
            }
            http_response_code($isNoSlot || $driveGatewayAdmissionResult->refusal === DriveGatewayAdmission::REFUSAL_REQUEST_RATE ? 429 : ($driveGatewayAdmissionResult->statusCode === 401 ? 401 : 503));
            echo json_encode(['reasonCode' => $isNoSlot ? 'TOO_MANY_REQUESTS' : (string)$driveGatewayAdmissionResult->refusal]);
            return false;
        }
        foreach ($laneParameters + [DriveAdmissionSlotFile::GATEWAY_PARAMETER => '1', DriveAdmissionSlotFile::ADMISSION_ID_PARAMETER => $driveGatewayAdmissionResult->admissionId] as $parameterName => $parameterValue) {
            $_SERVER[$parameterName] = $parameterValue;
        }
        return true;
    }
}
