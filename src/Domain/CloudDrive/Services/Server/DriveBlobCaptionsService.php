<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveBlobCaption;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveBlobCaptions;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveCaptionCandidate;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveCaptionCandidates;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveCaptionSettings;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceConflictException;

/**
 * Machine captions of pictures (K19, K20): the service never calls a model. The host lists the pictures that have none
 * (a live file, its current version a released picture with a READY TILE, no description), reads their TILE or PREVIEW
 * through E3, asks its own vision model and writes the caption back; the caption is kept per blob in a derivative row
 * (kind CAPTION, its JSON in `placeholder`, no object: it goes with the blob's other derivatives) and feeds the FACTS
 * point of every file showing the blob. On by default (`contentIndex.captions.enabled`); without the derivatives table
 * or with previews off there are no tiles and so no captions (code before schema).
 */
class DriveBlobCaptionsService extends Service
{
    /** @var int The caption's generator version in its row */
    public const int GENERATOR_VERSION = 1;

    public const string CAPTION_CONTENT_TYPE = 'application/json';

    /** Why captions are not taken here; null when they are */
    public function findCaptionsOffReason(): ?string
    {
        if (!DriveCaptionSettings::fromConfig()->enabled) {
            return 'machine captions are off for this tenant (contentIndex.captions.enabled)';
        }
        $driveBlobDerivativesService = $this->getDriveBlobDerivativesService();
        if (!$driveBlobDerivativesService->isEnabled()) {
            return 'previews are off here (derivatives.enabled): no tile to caption';
        }
        if (!$driveBlobDerivativesService->isDerivativesTablePresent()) {
            return 'the table DriveBlobDerivatives is missing (app:drive:schema:apply)';
        }
        return null;
    }

    /**
     * K19: pictures the host may caption, by node id ascending after `$afterNodeId` (the next page starts after the last
     * one): live, not system, the current version a released picture with a READY TILE, no description; without
     * `$includeCaptioned` only those without caption (with it: also captioned ones, with their caption, for a re-run
     * with another model). `$driveNodeIds` narrows to these files. Empty while captions are off.
     *
     * @param int[] $driveNodeIds
     */
    public function findCaptionCandidates(int $limit, int $afterNodeId = 0, array $driveNodeIds = [], bool $includeCaptioned = false): DriveCaptionCandidates
    {
        $driveCaptionCandidates = new DriveCaptionCandidates();
        if ($this->findCaptionsOffReason() !== null) {
            return $driveCaptionCandidates;
        }
        $limit = max(1, min(DriveCaptionSettings::fromConfig()->maxCandidatesPerPage, $limit));
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds), static fn(int $driveNodeId): bool => $driveNodeId > 0)));
        $derivativesTable = DBDriveBlobDerivativeModel::getTableName();
        $pictureTypes = DriveBlobDerivativesService::PICTURE_SOURCE_CONTENT_TYPES;
        $parameters = [
            DriveBlobDerivative::KIND_PREVIEW, DriveBlobDerivative::VARIANT_WEBP, DriveBlobDerivative::STATE_READY,
            DriveBlobDerivative::KIND_CAPTION, DriveBlobDerivative::VARIANT_CAPTION,
            DriveBlobDerivative::KIND_TILE, DriveBlobDerivative::VARIANT_WEBP, DriveBlobDerivative::STATE_READY,
            DriveBlob::STATE_RELEASED, ...$pictureTypes, $afterNodeId,
        ];
        $sql = 'SELECT "node"."id", "node"."driveSpaceId", "node"."name", "version"."id" AS "driveFileVersionId", "blob"."id" AS "driveBlobId", "blob"."contentType",
                    EXISTS (SELECT 1 FROM "' . $derivativesTable . '" "preview" WHERE "preview"."driveBlobId" = "blob"."id" AND "preview"."kind" = ? AND "preview"."variant" = ? AND "preview"."state" = ?) AS "hasPreview",
                    "caption"."placeholder" AS "captionJson"
             FROM "' . DBDriveNodeModel::getTableName() . '" "node"
             JOIN "' . DBDriveFileVersionModel::getTableName() . '" "version" ON "version"."id" = "node"."currentVersionId"
             JOIN "' . DBDriveBlobModel::getTableName() . '" "blob" ON "blob"."id" = "version"."driveBlobId"
             LEFT JOIN "' . $derivativesTable . '" "caption" ON "caption"."driveBlobId" = "blob"."id" AND "caption"."kind" = ? AND "caption"."variant" = ?
             WHERE EXISTS (SELECT 1 FROM "' . $derivativesTable . '" "tile" WHERE "tile"."driveBlobId" = "blob"."id" AND "tile"."kind" = ? AND "tile"."variant" = ? AND "tile"."state" = ?)
               AND "blob"."state" = ?
               AND lower(split_part("blob"."contentType", \';\', 1)) IN (' . implode(', ', array_fill(0, count($pictureTypes), '?')) . ')
               AND "node"."trashedAt" IS NULL AND "node"."isSystem" = FALSE
               AND ("node"."description" IS NULL OR btrim("node"."description") = \'\')
               AND "node"."id" > ?';
        if (!$includeCaptioned) {
            $sql .= ' AND "caption"."id" IS NULL';
        }
        if ($driveNodeIds !== []) {
            $sql .= ' AND "node"."id" IN (' . implode(', ', array_fill(0, count($driveNodeIds), '?')) . ')';
            array_push($parameters, ...$driveNodeIds);
        }
        $sql .= ' ORDER BY "node"."id" ASC LIMIT ' . $limit;
        foreach (EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative($sql, $parameters) as $row) {
            $driveCaptionCandidate = new DriveCaptionCandidate();
            $driveCaptionCandidate->driveNodeId = (int)$row['id'];
            $driveCaptionCandidate->driveSpaceId = (int)$row['driveSpaceId'];
            $driveCaptionCandidate->driveFileVersionId = (int)$row['driveFileVersionId'];
            $driveCaptionCandidate->driveBlobId = (int)$row['driveBlobId'];
            $driveCaptionCandidate->name = (string)$row['name'];
            $driveCaptionCandidate->contentType = $row['contentType'] !== null ? (string)$row['contentType'] : null;
            $driveCaptionCandidate->hasPreview = (bool)$row['hasPreview'];
            $driveCaptionCandidate->caption = DriveBlobCaption::fromStoredJson((int)$row['driveBlobId'], $row['captionJson'] !== null ? (string)$row['captionJson'] : null);
            $driveCaptionCandidates->add($driveCaptionCandidate);
        }
        return $driveCaptionCandidates;
    }

    /**
     * K20: keeps the host's caption of a file's picture (replacing the blob's caption) and writes the index tasks of
     * every file showing the blob. The caption was made from `$driveBlobCaption->driveBlobId`: when the file's current
     * version holds another blob now, `CAPTION_BLOB_CHANGED` (409) and nothing is written. The text is cleaned again here
     * ({@see DriveBlobCaption::sanitize()}).
     *
     * @throws DriveServiceConflictException CAPTIONS_OFF, CAPTION_BLOB_CHANGED
     * @throws NotFoundException no live picture file of this id
     */
    public function writeCaptionOfNode(int $driveNodeId, DriveBlobCaption $driveBlobCaption): DriveBlobCaption
    {
        $captionsOffReason = $this->findCaptionsOffReason();
        if ($captionsOffReason !== null) {
            throw DriveServiceConflictException::withReason(DriveReasonCodes::CAPTIONS_OFF, 'The caption was not kept: ' . $captionsOffReason . '.');
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $row = $connection->fetchAssociative(
            'SELECT "blob"."id" AS "driveBlobId", "blob"."driveSpaceId", "blob"."contentType", "blob"."state"
             FROM "' . DBDriveNodeModel::getTableName() . '" "node"
             JOIN "' . DBDriveFileVersionModel::getTableName() . '" "version" ON "version"."id" = "node"."currentVersionId"
             JOIN "' . DBDriveBlobModel::getTableName() . '" "blob" ON "blob"."id" = "version"."driveBlobId"
             WHERE "node"."id" = ? AND "node"."trashedAt" IS NULL',
            [$driveNodeId]
        );
        if (!is_array($row) || !DriveBlobDerivativesService::isPictureSourceContentType($row['contentType'] !== null ? (string)$row['contentType'] : null)) {
            throw new NotFoundException(sprintf('Drive node %d is no live picture file whose caption could be kept.', $driveNodeId));
        }
        if ((int)$row['driveBlobId'] !== $driveBlobCaption->driveBlobId || $row['state'] !== DriveBlob::STATE_RELEASED) {
            throw DriveServiceConflictException::withReason(
                DriveReasonCodes::CAPTION_BLOB_CHANGED,
                sprintf('The caption was made from blob %d, but drive node %d now shows blob %d: caption its current version again.', $driveBlobCaption->driveBlobId, $driveNodeId, (int)$row['driveBlobId'])
            );
        }
        $storedJson = $driveBlobCaption->toStoredJson();
        $connection->executeStatement(
            'INSERT INTO "' . DBDriveBlobDerivativeModel::getTableName() . '" ("driveSpaceId", "driveBlobId", "kind", "variant", "state", "contentType", "byteSize", "placeholder", "sha256", "generatorVersion", "priority", "attempts", "created", "updated")
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, NOW(), NOW())
             ON CONFLICT ("driveBlobId", "kind", "variant") DO UPDATE SET "state" = EXCLUDED."state", "contentType" = EXCLUDED."contentType",
                 "byteSize" = EXCLUDED."byteSize", "placeholder" = EXCLUDED."placeholder", "sha256" = EXCLUDED."sha256",
                 "generatorVersion" = EXCLUDED."generatorVersion", "updated" = NOW()',
            [
                (int)$row['driveSpaceId'], $driveBlobCaption->driveBlobId, DriveBlobDerivative::KIND_CAPTION, DriveBlobDerivative::VARIANT_CAPTION,
                DriveBlobDerivative::STATE_READY, self::CAPTION_CONTENT_TYPE, strlen($storedJson), $storedJson, hash('sha256', $storedJson), self::GENERATOR_VERSION,
            ]
        );
        // a caption is new about the file: its task goes ahead of the backfill
        $this->getDriveIndexTasksService()->writeTasksForFilesOfBlob($driveBlobCaption->driveBlobId, DriveIndexTask::PRIORITY_CHANGE);
        return $driveBlobCaption;
    }

    /**
     * The captions of the given blobs: none without the table, and none while captions are off for the tenant (the next
     * indexing of a file leaves its caption out; the rows stay and count again once captions are on)
     *
     * @param int[] $driveBlobIds
     */
    public function findCaptionsOfBlobIds(array $driveBlobIds): DriveBlobCaptions
    {
        $driveBlobCaptions = new DriveBlobCaptions();
        $driveBlobIds = array_values(array_unique(array_filter(array_map('intval', $driveBlobIds))));
        if ($driveBlobIds === [] || !DriveCaptionSettings::fromConfig()->enabled || !$this->getDriveBlobDerivativesService()->isDerivativesTablePresent()) {
            return $driveBlobCaptions;
        }
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT "driveBlobId", "placeholder" FROM "' . DBDriveBlobDerivativeModel::getTableName() . '"
             WHERE "kind" = ? AND "variant" = ? AND "state" = ? AND "driveBlobId" IN (' . implode(', ', array_fill(0, count($driveBlobIds), '?')) . ')',
            [DriveBlobDerivative::KIND_CAPTION, DriveBlobDerivative::VARIANT_CAPTION, DriveBlobDerivative::STATE_READY, ...$driveBlobIds]
        );
        foreach ($rows as $row) {
            $driveBlobCaption = DriveBlobCaption::fromStoredJson((int)$row['driveBlobId'], $row['placeholder'] !== null ? (string)$row['placeholder'] : null);
            if ($driveBlobCaption instanceof DriveBlobCaption && $driveBlobCaption->hasText()) {
                $driveBlobCaptions->add($driveBlobCaption);
            }
        }
        return $driveBlobCaptions;
    }

    public function findCaptionOfBlob(int $driveBlobId): ?DriveBlobCaption
    {
        return $this->findCaptionsOfBlobIds([$driveBlobId])->findCaptionOfBlob($driveBlobId);
    }

    /**
     * The caption of the picture a file shows now: its current version's released blob, when that is a picture with a
     * caption that has text. Null for a folder, a file without current version, another type, a picture without
     * caption, while captions are off or without the derivatives table (reads stored rows only: code before schema).
     * The caller has read the node under its rights; the caption adds no right of its own.
     */
    public function findCaptionOfNode(DriveNode $driveNode): ?DriveBlobCaption
    {
        if (!$driveNode->isFile() || $driveNode->currentVersionId === null) {
            return null;
        }
        $row = EntityManagerFactory::getInstance()->getConnection()->fetchAssociative(
            'SELECT "blob"."id" AS "driveBlobId", "blob"."contentType"
             FROM "' . DBDriveFileVersionModel::getTableName() . '" "version"
             JOIN "' . DBDriveBlobModel::getTableName() . '" "blob" ON "blob"."id" = "version"."driveBlobId"
             WHERE "version"."id" = ? AND "version"."driveNodeId" = ? AND "blob"."state" = ?',
            [(int)$driveNode->currentVersionId, (int)$driveNode->id, DriveBlob::STATE_RELEASED]
        );
        if (!is_array($row) || !DriveBlobDerivativesService::isPictureSourceContentType($row['contentType'] !== null ? (string)$row['contentType'] : null)) {
            return null;
        }
        $driveBlobCaption = $this->findCaptionOfBlob((int)$row['driveBlobId']);
        return $driveBlobCaption !== null && $driveBlobCaption->text !== '' ? $driveBlobCaption : null;
    }

    protected function getDriveBlobDerivativesService(): DriveBlobDerivativesService
    {
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        return $driveBlobDerivativesService;
    }

    protected function getDriveIndexTasksService(): DriveIndexTasksService
    {
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        return $driveIndexTasksService;
    }
}
