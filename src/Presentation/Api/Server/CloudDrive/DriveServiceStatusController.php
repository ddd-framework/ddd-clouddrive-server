<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveProviderMalwareScansService;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveSpaceKindSettings;
use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveSpaceKindSettingsList;
use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveSystemFolderSettingsList;
use DDD\Domain\CloudDrive\Entities\Server\Uploads\DriveTransferSettings;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionHandler;
use DDD\Domain\CloudDrive\Services\Server\ClamdDriveMalwareScannerService;
use DDD\Domain\CloudDrive\Services\Server\DriveMalwareScannersService;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveOcrService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveScanLimitsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveTransfersService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveServiceSettingsResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveServiceStatusResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Route;
use Throwable;

/** L. Status and settings (docs/api.md L1, L2) */
#[Route('/api/drive')]
class DriveServiceStatusController extends DriveServiceController
{
    /** L1: scanner, signature age, ingest backlog, renditions, transfers prepared too long (SYSTEM) */
    #[Get('/system/status')]
    #[Summary('DriveService Status')]
    #[DriveRoute(systemOnly: true)]
    public function getDriveServiceStatus(
        DriveMalwareScannersService $driveMalwareScannersService,
        DriveOfficeRenditionsService $driveOfficeRenditionsService,
        DriveTransfersService $driveTransfersService
    ): DriveServiceStatusResponseDto {
        return static::collectStatusWithScanLimitProbe($driveMalwareScannersService, $driveOfficeRenditionsService, $driveTransfersService, true);
    }

    /**
     * L1's facts without the scan limit probe, as read by `/metrics` ({@see DriveMetricsController}); the 3.4.0
     * signature, see {@see collectStatusWithScanLimitProbe()}
     */
    public static function collectStatus(
        DriveMalwareScannersService $driveMalwareScannersService,
        DriveOfficeRenditionsService $driveOfficeRenditionsService,
        DriveTransfersService $driveTransfersService
    ): DriveServiceStatusResponseDto {
        return static::collectStatusWithScanLimitProbe($driveMalwareScannersService, $driveOfficeRenditionsService, $driveTransfersService, false);
    }

    /**
     * L1's facts, also read by `/metrics` ({@see DriveMetricsController}). Multi-tenant mode asks no shared clamd here:
     * `isScannerReachable` true, no signature age, no problem text (the platform monitors clamd itself), and the scan
     * limit's problem from the settings only. `$probesScanLimit`: ask clamd whether it takes a stream of the largest
     * accepted file ({@see ClamdDriveMalwareScannerService::probeStreamMaxLength()}, up to a second; L1 does, `/metrics` not).
     */
    public static function collectStatusWithScanLimitProbe(
        DriveMalwareScannersService $driveMalwareScannersService,
        DriveOfficeRenditionsService $driveOfficeRenditionsService,
        DriveTransfersService $driveTransfersService,
        bool $probesScanLimit
    ): DriveServiceStatusResponseDto {
        /** @var DriveScanLimitsService $driveScanLimitsService */
        $driveScanLimitsService = DDDService::instance()->getService(DriveScanLimitsService::class);
        $responseDto = new DriveServiceStatusResponseDto();
        $responseDto->scannerName = $driveMalwareScannersService->findConfiguredScannerName();
        $driveMalwareScanner = $driveMalwareScannersService->findConfiguredScanner();
        if ($driveMalwareScanner instanceof ClamdDriveMalwareScannerService && DriveTenantContextService::instance()->isMultiTenantMode()) {
            // multi-tenant: the shared clamd is reached from ingest consumers only and is the platform's to monitor; a
            // tenant learns nothing of it here (no reply text of clamd reaches a tenant, §3.3.17)
            $responseDto->isScannerReachable = true;
            $responseDto->scannerProblem = null;
            $responseDto->scanLimitProblem = $driveMalwareScanner->findScanLimitProblem(false);
        } elseif ($driveMalwareScanner instanceof ClamdDriveMalwareScannerService) {
            $responseDto->isScannerReachable = $driveMalwareScanner->isReachable();
            $versionReply = $responseDto->isScannerReachable ? $driveMalwareScanner->findVersion() : null;
            $responseDto->signatureAgeHours = static::findSignatureAgeHours($versionReply);
            $responseDto->scannerProblem = $driveMalwareScanner->findSignatureRefusal();
            $responseDto->scanLimitProblem = $driveMalwareScanner->findScanLimitProblem($probesScanLimit && $responseDto->isScannerReachable);
        } else {
            $responseDto->isScannerReachable = $driveMalwareScanner !== null;
            $responseDto->scannerProblem = $driveMalwareScanner === null ? 'no malware scanner configured' : null;
        }
        if ($driveMalwareScanner !== null) {
            $responseDto->scanLimitBytes = $driveMalwareScannersService->findMaxScannableFileBytes();
            $responseDto->largestAcceptedFileBytes = $driveScanLimitsService->findLargestAcceptedFileBytes();
        }
        $responseDto->ingestBacklog = static::countWaitingMessages(DriveIngestVersionHandler::TRANSPORT);
        $responseDto->bulkIngestBacklog = static::countWaitingMessages(DriveIngestVersionHandler::BULK_TRANSPORT);
        $driveOfficeRenditionSettings = $driveOfficeRenditionsService->getSettings();
        $responseDto->renditionsEnabled = $driveOfficeRenditionSettings->enabled;
        $responseDto->converterSandboxProblem = $driveOfficeRenditionSettings->converterSandboxProblem;
        $responseDto->renditionRoutingProblem = $responseDto->renditionsEnabled ? $driveOfficeRenditionsService->findRenditionRoutingProblem() : null;
        static::addOcrStatus($responseDto, $probesScanLimit);
        $warningMinutes = (int)(DriveServerSettings::get('settings.preparedTransferWarningMinutes') ?? 60);
        foreach ($driveTransfersService->findTransfersPreparedLongerThan($warningMinutes)->getElements() as $driveTransfer) {
            $responseDto->staleTransferIds[] = (int)$driveTransfer->id;
        }
        return $responseDto;
    }

    /**
     * OCR on (content index and `contentIndex.ocr` on) and what keeps it from reading; the language data is asked from
     * tesseract only with `$checksLanguages` (L1), `/metrics` checks the tools. Never throws.
     */
    public static function addOcrStatus(DriveServiceStatusResponseDto $responseDto, bool $checksLanguages): void
    {
        try {
            $driveContentIndexSettings = DriveContentIndexSettings::fromConfig();
            $responseDto->ocrEnabled = $driveContentIndexSettings->isActive() && $driveContentIndexSettings->ocr->isActive();
            if (!$responseDto->ocrEnabled) {
                return;
            }
            /** @var DriveOcrService $driveOcrService */
            $driveOcrService = DDDService::instance()->getService(DriveOcrService::class);
            $isMultiTenantMode = DriveTenantContextService::instance()->isMultiTenantMode();
            $responseDto->ocrProblem = $checksLanguages
                ? $driveOcrService->findOcrProblem($driveContentIndexSettings->ocr, $isMultiTenantMode)
                : (($unavailabilityReason = $driveOcrService->findUnavailabilityReason($isMultiTenantMode)) !== null ? 'OCR is on but cannot run: ' . $unavailabilityReason : null);
        } catch (Throwable $throwable) {
            $responseDto->ocrProblem = 'OCR status unknown: ' . $throwable->getMessage();
        }
    }

    /** L2: what a client must know: part sizes, excluded names, system folders, renditions, space kinds */
    #[Get('/settings')]
    #[Summary('DriveService Settings')]
    #[DriveRoute]
    public function getDriveServiceSettings(DriveOfficeRenditionsService $driveOfficeRenditionsService): DriveServiceSettingsResponseDto
    {
        /** @var DriveMalwareScannersService $driveMalwareScannersService */
        $driveMalwareScannersService = DDDService::instance()->getService(DriveMalwareScannersService::class);
        $driveTransferSettings = DriveTransferSettings::fromConfig();
        $responseDto = new DriveServiceSettingsResponseDto();
        $responseDto->partBytes = $driveTransferSettings->partBytes;
        $responseDto->singlePartMaxBytes = $driveTransferSettings->singlePartMaxBytes;
        $responseDto->multipartThresholdBytes = (int)(DriveServerSettings::get('settings.multipartThresholdBytes') ?? 0);
        $responseDto->workingCopyExcludedNames = array_values(array_map('strval', (array)(DriveServerSettings::get('settings.workingCopyExcludedNames') ?? [])));
        $responseDto->systemFolders = DriveSystemFolderSettingsList::fromConfig();
        $driveOfficeRenditionSettings = $driveOfficeRenditionsService->getSettings();
        $responseDto->officeRenditionsEnabled = $driveOfficeRenditionSettings->enabled;
        $responseDto->officeRenditionMaxSourceBytes = $driveOfficeRenditionSettings->maxSourceBytes;
        // null = no scan limit known (no scanner, a scanner without one): a client warns only when it knows one
        $responseDto->maxScannableFileBytes = $driveMalwareScannersService->findMaxScannableFileBytes();
        /** @var DriveProviderMalwareScansService $driveProviderMalwareScansService */
        $driveProviderMalwareScansService = DDDService::instance()->getService(DriveProviderMalwareScansService::class);
        $responseDto->providerScanVerdictMaxFileBytes = $driveProviderMalwareScansService->getMaxFileBytes();
        $responseDto->spaceKinds = new DriveSpaceKindSettingsList();
        $spaceKinds = (array)(DriveServerSettings::get('spaceKinds') ?? []);
        $defaultKind = (array)($spaceKinds['default'] ?? []);
        foreach ($spaceKinds as $kindName => $kindSettings) {
            $kindSettings = array_replace($defaultKind, (array)$kindSettings);
            $driveSpaceKindSettings = new DriveSpaceKindSettings();
            $driveSpaceKindSettings->kind = (string)$kindName;
            $driveSpaceKindSettings->label = isset($kindSettings['label']) ? (string)$kindSettings['label'] : null;
            foreach (['quotaBytes', 'maxFileSizeBytes', 'keptVersions', 'versionRetentionDays', 'trashRetentionDays'] as $settingName) {
                $driveSpaceKindSettings->$settingName = isset($kindSettings[$settingName]) ? (int)$kindSettings[$settingName] : null;
            }
            $responseDto->spaceKinds->add($driveSpaceKindSettings);
        }
        return $responseDto;
    }

    /** Hours since the signature date of clamd's VERSION answer; null without one */
    public static function findSignatureAgeHours(?string $versionReply): ?int
    {
        $versionParts = explode('/', (string)$versionReply);
        $signatureDate = count($versionParts) >= 3 ? trim($versionParts[2]) : '';
        $signatureTime = $signatureDate !== '' ? \DateTimeImmutable::createFromFormat('D M j H:i:s Y', (string)preg_replace('/\s+/', ' ', $signatureDate), new \DateTimeZone('UTC')) : false;
        return $signatureTime !== false ? intdiv(time() - $signatureTime->getTimestamp(), 3600) : null;
    }

    /** The messages waiting in a transport's queue (the Messenger table) */
    public static function countWaitingMessages(string $queueName): int
    {
        try {
            return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE queue_name = ? AND delivered_at IS NULL',
                [$queueName]
            );
        } catch (Throwable) {
            // the table is created by app:drive:schema:apply; before that there is no backlog to count
            return 0;
        }
    }
}
