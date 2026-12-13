<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security\Gateway;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One record of the admission slot file ({@see DriveAdmissionSlotFile}). A plain object, not a DDD value object: the
 * `admit` pool runs without the framework's kernel.
 */
#[Exclude]
class DriveAdmissionSlotRecord
{
    public int $slotIndex = 0;

    /** @var string One of DriveAdmissionSlotFile::STATE_* */
    public string $state = DriveAdmissionSlotFile::STATE_FREE;

    /** The main-pool child that holds it (READING_BODY, BOUND), else 0 */
    public int $processId = 0;

    /** Unix seconds of the admission, the bind, or the first sight of a broken record */
    public int $since = 0;

    public string $admissionId = '';

    public string $tenantId = DriveAdmissionSlotFile::DEFAULT_TENANT_ID;

    /** READING_BODY: the declared length of the body (caps the bytes one window requires); else 0 */
    public int $declaredBodyLength = 0;

    /** READING_BODY: Unix seconds of the last progress checkpoint; else 0 */
    public int $progressCheckpointAt = 0;

    /** READING_BODY: the child's read bytes (`rchar`) at the checkpoint; 0 = not read yet (the next judgement sets it) */
    public int $progressCheckpointBytes = 0;

    /** The holding child's start time (field 22 of `/proc/<pid>/stat`): tells it from a later process with its pid; 0 = unknown */
    public int $processStartTime = 0;

    /** @var string The class of the call that holds it (DriveAdmissionSlotFile::CALL_CLASS_*) */
    public string $callClass = DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE;

    public static function create(string $state, int $processId, int $since, string $admissionId, string $tenantId): static
    {
        $record = new static();
        $record->state = $state;
        $record->processId = $processId;
        $record->since = $since;
        $record->admissionId = $admissionId;
        $record->tenantId = $tenantId;
        return $record;
    }

    public static function free(int $slotIndex = 0): static
    {
        $record = static::create(DriveAdmissionSlotFile::STATE_FREE, 0, 0, '', DriveAdmissionSlotFile::DEFAULT_TENANT_ID);
        $record->slotIndex = $slotIndex;
        return $record;
    }

    public static function unknown(int $slotIndex, int $since): static
    {
        $record = static::create(DriveAdmissionSlotFile::STATE_UNKNOWN, 0, $since, '', DriveAdmissionSlotFile::DEFAULT_TENANT_ID);
        $record->slotIndex = $slotIndex;
        return $record;
    }

    public function isOccupied(): bool
    {
        return $this->state !== DriveAdmissionSlotFile::STATE_FREE;
    }
}
