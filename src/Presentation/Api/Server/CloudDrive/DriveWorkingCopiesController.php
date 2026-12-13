<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWriteFields;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolution;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolutions;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChange;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChanges;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyEntries;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveChangesService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Domain\CloudDrive\Services\Server\DriveWorkingCopiesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveSpaceGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveAcknowledgeRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveChangeEventsListResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveChangeSequenceResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveCommitRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveCommitResultResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveDiscardRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DrivePullRequestRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DrivePullRequestResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveRestoreGrantRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveRestoreGrantResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveRestoreGrantsRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveRestoreGrantsResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveStagedUploadsResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveStageRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveWorkingCopyChangesRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveWorkingCopyChangesResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveWorkingCopyEntriesRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveWorkingCopyEntriesResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveWorkingCopyFilesResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveWorkingCopyGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveWorkingCopyKeyRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveWorkingCopyRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Put;
use DDD\Presentation\Base\Router\Routes\Route;

/**
 * I. Working copies (docs/api.md I1-I15; the byte routes I16-I19 are {@see DriveContentBytesController}'s). Every route
 * needs the write right on the working copy's space; cursors are `spaceSeq`.
 */
#[Route('/api/drive')]
class DriveWorkingCopiesController extends DriveServiceController
{
    public const int MAX_STAGED_CHANGES = 1000;

    /** I14B: the most blobs one call grants */
    public const int MAX_RESTORE_GRANTS = 1000;

    /** I1: finds or creates the working copy of a key */
    #[Put('/spaces/{driveSpaceId}/workingCopies/{workingCopyKey}')]
    #[Summary('DriveWorkingCopy Find Or Create')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_WORKING_COPY)]
    public function findOrCreateDriveWorkingCopy(DriveWorkingCopyKeyRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveWorkingCopyGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        return DriveServerResponses::buildWorkingCopyResponse($driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, $requestDto->workingCopyKey));
    }

    /** I2: the working copy of a key (404 none) */
    #[Get('/spaces/{driveSpaceId}/workingCopies/{workingCopyKey}')]
    #[Summary('DriveWorkingCopy By Key')]
    #[DriveRoute]
    public function getDriveWorkingCopyByKey(DriveWorkingCopyKeyRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveWorkingCopyGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        return static::requireFound($driveWorkingCopiesService->findWorkingCopy($driveSpace, $requestDto->workingCopyKey));
    }

    /** I3: the space's newest working copy (404 none) */
    #[Get('/spaces/{driveSpaceId}/newestWorkingCopy')]
    #[Summary('DriveWorkingCopy Newest')]
    #[DriveRoute]
    public function getNewestDriveWorkingCopy(DriveSpaceGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveWorkingCopyGetResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        return static::requireFound($driveWorkingCopiesService->findNewestWorkingCopy($driveSpace));
    }

    /** I4: the space's newest `spaceSeq` */
    #[Get('/spaces/{driveSpaceId}/changeSequence')]
    #[Summary('DriveSpace Change Sequence')]
    #[DriveRoute]
    public function getDriveSpaceChangeSequence(DriveSpaceGetRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveChangesService $driveChangesService): DriveChangeSequenceResponseDto
    {
        $driveSpace = $driveSpacesService->requireSpaceWithRight($requestDto->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $responseDto = new DriveChangeSequenceResponseDto();
        $responseDto->spaceSeq = $driveChangesService->findNewestChangeId((int)$driveSpace->id);
        return $responseDto;
    }

    /** I5: one working copy with `isPullRequested` */
    #[Get('/workingCopies/{driveWorkingCopyId}')]
    #[Summary('DriveWorkingCopy Details')]
    #[DriveRoute]
    public function getDriveWorkingCopy(DriveWorkingCopyRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveWorkingCopyGetResponseDto
    {
        return DriveServerResponses::buildWorkingCopyResponse(static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService));
    }

    /** I6: the base map (at most 50 000 files) */
    #[Get('/workingCopies/{driveWorkingCopyId}/baseMap')]
    #[Summary('DriveWorkingCopy Base Map')]
    #[DriveRoute]
    public function getDriveWorkingCopyBaseMap(DriveWorkingCopyRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveWorkingCopyFilesResponseDto
    {
        $responseDto = new DriveWorkingCopyFilesResponseDto();
        $responseDto->files = $driveWorkingCopiesService->buildBaseMap(static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService));
        $driveWorkingCopiesService->applyBlobFacts($responseDto->files->getElements());
        return $responseDto;
    }

    /** I7: the entries (all, the current ones with `currentOnly`, or the one of `path`) */
    #[Get('/workingCopies/{driveWorkingCopyId}/entries')]
    #[Summary('DriveWorkingCopyEntries List')]
    #[DriveRoute]
    public function listDriveWorkingCopyEntries(DriveWorkingCopyEntriesRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveWorkingCopyEntriesResponseDto
    {
        $driveWorkingCopy = static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService);
        $responseDto = new DriveWorkingCopyEntriesResponseDto();
        if ($requestDto->path !== null && $requestDto->path !== '') {
            $responseDto->entries = new DriveWorkingCopyEntries();
            $driveWorkingCopyEntry = $driveWorkingCopiesService->findEntryByPath($driveWorkingCopy, $requestDto->path);
            if ($driveWorkingCopyEntry !== null) {
                $responseDto->entries->add($driveWorkingCopyEntry);
            }
            return $responseDto;
        }
        $responseDto->entries = $requestDto->currentOnly ? $driveWorkingCopiesService->findCurrentEntries($driveWorkingCopy) : $driveWorkingCopiesService->findEntries($driveWorkingCopy);
        return $responseDto;
    }

    /** I8: stages changes (at most 1000); each upload carries its I16/I17/I18 URLs and the working-copy token */
    #[Post('/workingCopies/{driveWorkingCopyId}/stage')]
    #[Summary('DriveWorkingCopy Stage')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_STAGE)]
    public function stageDriveWorkingCopyChanges(DriveStageRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveStagedUploadsResponseDto
    {
        if (count($requestDto->changes) > self::MAX_STAGED_CHANGES) {
            throw new BadRequestException(sprintf('At most %d changes per call.', self::MAX_STAGED_CHANGES));
        }
        $driveWorkingCopy = static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService);
        $driveStagedChanges = new DriveStagedChanges();
        foreach (static::toArrays($requestDto->changes) as $change) {
            if (!is_array($change) || !isset($change['path']) || !is_string($change['path'])) {
                throw new BadRequestException('Every change names its path.');
            }
            $driveStagedChange = new DriveStagedChange();
            $driveStagedChange->path = $change['path'];
            $driveStagedChange->changeKind = isset($change['changeKind']) ? (string)$change['changeKind'] : $driveStagedChange->changeKind;
            $driveStagedChange->previousPath = isset($change['previousPath']) ? (string)$change['previousPath'] : null;
            $driveStagedChange->baseVersionId = isset($change['baseVersionId']) ? (int)$change['baseVersionId'] : null;
            $driveStagedChange->sha256 = isset($change['sha256']) ? strtolower((string)$change['sha256']) : null;
            $driveStagedChange->contentMd5 = isset($change['contentMd5']) ? (string)$change['contentMd5'] : null;
            $driveStagedChange->sizeBytes = (int)($change['sizeBytes'] ?? 0);
            $driveStagedChange->contentType = isset($change['contentType']) ? (string)$change['contentType'] : null;
            $driveStagedChange->conversationKey = isset($change['conversationKey']) ? (string)$change['conversationKey'] : null;
            $driveStagedChanges->add($driveStagedChange);
        }
        $responseDto = new DriveStagedUploadsResponseDto();
        $responseDto->stagedUploads = $driveWorkingCopiesService->stageChanges($driveWorkingCopy, $driveStagedChanges);
        return $responseDto;
    }

    /** I9: drops staged paths */
    #[Post('/workingCopies/{driveWorkingCopyId}/discard')]
    #[Summary('DriveWorkingCopy Discard')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_WORKING_COPY)]
    public function discardDriveWorkingCopyChanges(DriveDiscardRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveWorkingCopyGetResponseDto
    {
        $driveWorkingCopy = static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService);
        $driveWorkingCopiesService->discardChanges($driveWorkingCopy, array_map('strval', $requestDto->paths));
        return DriveServerResponses::buildWorkingCopyResponse($driveWorkingCopy);
    }

    /** I10: commits staged entries; a repeat with the same operation key answers the stored result */
    #[Post('/workingCopies/{driveWorkingCopyId}/commit')]
    #[Summary('DriveWorkingCopy Commit')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function commitDriveWorkingCopyChanges(DriveCommitRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveCommitResultResponseDto
    {
        $driveWorkingCopy = static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService);
        $driveCommitResolutions = null;
        if ($requestDto->resolutions !== null) {
            $driveCommitResolutions = new DriveCommitResolutions();
            foreach (static::toArrays($requestDto->resolutions) as $resolution) {
                $driveCommitResolution = new DriveCommitResolution();
                $driveCommitResolution->path = (string)($resolution['path'] ?? '');
                $driveCommitResolution->resolution = strtolower((string)($resolution['resolution'] ?? DriveCommitResolution::RESOLUTION_MINE));
                if (!in_array($driveCommitResolution->resolution, DriveCommitResolution::RESOLUTIONS, true)) {
                    throw new BadRequestException(sprintf('A resolution is one of %s.', implode(', ', DriveCommitResolution::RESOLUTIONS)));
                }
                $driveCommitResolution->bothName = isset($resolution['bothName']) ? (string)$resolution['bothName'] : null;
                $driveCommitResolutions->add($driveCommitResolution);
            }
        }
        $responseDto = new DriveCommitResultResponseDto();
        $responseDto->result = $driveWorkingCopiesService->commitChanges(
            $driveWorkingCopy,
            $requestDto->message,
            $requestDto->paths !== null ? array_map('strval', $requestDto->paths) : null,
            $driveCommitResolutions,
            $requestDto->conversationKey,
            DriveFileWriteFields::requireKnownOrigin($requestDto->origin) ?? DriveNode::ORIGIN_AGENT
        );
        $driveWorkingCopiesService->applyBlobFacts([...($responseDto->result->committedFiles?->getElements() ?? []), ...($responseDto->result->conflictedFiles?->getElements() ?? [])]);
        return $responseDto;
    }

    /** I11: what others changed after `after` (a `spaceSeq`) */
    #[Get('/workingCopies/{driveWorkingCopyId}/changes')]
    #[Summary('DriveWorkingCopy Changes')]
    #[DriveRoute]
    public function listDriveWorkingCopyChanges(DriveWorkingCopyChangesRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveWorkingCopyChangesResponseDto
    {
        $driveWorkingCopy = static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService);
        $responseDto = new DriveWorkingCopyChangesResponseDto();
        $responseDto->changes = $driveWorkingCopiesService->findChangesSince($driveWorkingCopy, $requestDto->after, max(1, min(DriveChangesService::MAX_CHANGES_PER_PAGE, $requestDto->limit ?? DriveChangesService::MAX_CHANGES_PER_PAGE)));
        $driveWorkingCopiesService->applyBlobFacts($responseDto->changes->changedFiles?->getElements() ?? []);
        return $responseDto;
    }

    /** I12: the changes made through this working copy */
    #[Get('/workingCopies/{driveWorkingCopyId}/ownChanges')]
    #[Summary('DriveWorkingCopy Own Changes')]
    #[DriveRoute]
    public function listOwnDriveWorkingCopyChanges(DriveWorkingCopyChangesRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService, DriveChangesService $driveChangesService): DriveChangeEventsListResponseDto
    {
        $driveWorkingCopy = static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService);
        $eventTypes = $requestDto->eventTypes !== null && trim($requestDto->eventTypes) !== ''
            ? array_values(array_filter(array_map('trim', explode(',', strtoupper($requestDto->eventTypes))), 'strlen'))
            : null;
        $responseDto = new DriveChangeEventsListResponseDto();
        $responseDto->driveChangeEvents = $driveChangesService->findChangesOfWorkingCopy($driveWorkingCopy, $eventTypes, max(1, min(DriveChangesService::MAX_CHANGES_PER_PAGE, $requestDto->limit ?? 500)));
        return $responseDto;
    }

    /** I13: the runner applied the changes up to `toCursor` */
    #[Post('/workingCopies/{driveWorkingCopyId}/acknowledge')]
    #[Summary('DriveWorkingCopy Acknowledge')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_WORKING_COPY)]
    public function acknowledgeDriveWorkingCopyChanges(DriveAcknowledgeRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveWorkingCopyGetResponseDto
    {
        $driveWorkingCopy = static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService);
        $driveWorkingCopiesService->acknowledgeChanges($driveWorkingCopy, $requestDto->toCursor);
        return DriveServerResponses::buildWorkingCopyResponse($driveWorkingCopy);
    }

    /** I14: the I19 path of a blob of the space and the working-copy token (READ_RESTORE) for `X-Drive-Token` */
    #[Post('/workingCopies/{driveWorkingCopyId}/restoreGrants')]
    #[Summary('DriveWorkingCopy Restore Grant')]
    #[DriveRoute]
    public function createDriveRestoreGrant(DriveRestoreGrantRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService, DriveContentGrantsService $driveContentGrantsService): DriveRestoreGrantResponseDto
    {
        $driveWorkingCopy = static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService);
        $responseDto = new DriveRestoreGrantResponseDto();
        $responseDto->grant = $driveContentGrantsService->createWorkspaceRestoreGrant($driveWorkingCopy, $requestDto->driveBlobId, $requestDto->fileName);
        return $responseDto;
    }

    /**
     * I14B: the restore reads of several blobs in one call (a sandbox claim or pull of many files): one grant per
     * restorable blob, the others listed in `refusedDriveBlobIds` (the rules of I14). At most {@see MAX_RESTORE_GRANTS}.
     */
    #[Post('/workingCopies/{driveWorkingCopyId}/restoreGrants/batch')]
    #[Summary('DriveWorkingCopy Restore Grants')]
    #[DriveRoute]
    public function createDriveRestoreGrants(DriveRestoreGrantsRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService, DriveContentGrantsService $driveContentGrantsService): DriveRestoreGrantsResponseDto
    {
        $driveBlobIds = array_values(array_unique(array_filter(array_map('intval', $requestDto->driveBlobIds), static fn(int $driveBlobId): bool => $driveBlobId > 0)));
        if (count($driveBlobIds) > static::MAX_RESTORE_GRANTS) {
            throw new BadRequestException(sprintf('At most %d blobs are granted per call.', static::MAX_RESTORE_GRANTS));
        }
        $driveWorkingCopy = static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService);
        $responseDto = new DriveRestoreGrantsResponseDto();
        $responseDto->grants = $driveContentGrantsService->createWorkspaceRestoreGrants($driveWorkingCopy, $driveBlobIds);
        foreach ($driveBlobIds as $driveBlobId) {
            if ($responseDto->grants->findByDriveBlobId($driveBlobId) === null) {
                $responseDto->refusedDriveBlobIds[] = $driveBlobId;
            }
        }
        return $responseDto;
    }

    /** I15: marks a pull, or takes the mark with `consume=true` (a column, 24 h) */
    #[Post('/workingCopies/{driveWorkingCopyId}/pullRequest')]
    #[Summary('DriveWorkingCopy Pull Request')]
    #[DriveRoute(mutating: true, operationKey: true, resultKind: DriveRoute::RESULT_RAW)]
    public function requestDriveWorkingCopyPull(DrivePullRequestRequestDto $requestDto, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DrivePullRequestResponseDto
    {
        $driveWorkingCopy = static::requireWorkingCopy($requestDto->driveWorkingCopyId, $driveSpacesService, $driveWorkingCopiesService);
        $responseDto = new DrivePullRequestResponseDto();
        if ($requestDto->consume) {
            $responseDto->wasConsumed = $driveWorkingCopiesService->consumePullRequest($driveWorkingCopy);
            $responseDto->isPullRequested = false;
            return $responseDto;
        }
        $driveWorkingCopiesService->requestPull($driveWorkingCopy);
        $responseDto->isPullRequested = $driveWorkingCopiesService->isPullRequested($driveWorkingCopy);
        return $responseDto;
    }

    /**
     * A working copy whose space the caller may write (404 otherwise)
     *
     * @throws NotFoundException
     */
    public static function requireWorkingCopy(int $driveWorkingCopyId, DriveSpacesService $driveSpacesService, DriveWorkingCopiesService $driveWorkingCopiesService): DriveWorkingCopy
    {
        $driveWorkingCopy = $driveWorkingCopiesService->find($driveWorkingCopyId, false);
        if (!$driveWorkingCopy instanceof DriveWorkingCopy || $driveSpacesService->findSpaceWithRight((int)$driveWorkingCopy->driveSpaceId, DBDriveSpace::RIGHT_WRITE) === null) {
            throw new NotFoundException(sprintf('Working copy %d not found.', $driveWorkingCopyId));
        }
        return $driveWorkingCopiesService->repairCursorBeyondSpaceSequence($driveWorkingCopy);
    }

    /**
     * @throws NotFoundException
     */
    public static function requireFound(?DriveWorkingCopy $driveWorkingCopy): DriveWorkingCopyGetResponseDto
    {
        if ($driveWorkingCopy === null) {
            throw new NotFoundException('No such working copy.');
        }
        return DriveServerResponses::buildWorkingCopyResponse($driveWorkingCopy);
    }
}
