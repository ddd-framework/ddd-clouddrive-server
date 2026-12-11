<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security\Gateway;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The records of the admission slot file, by slot index. A plain collection (the `admit` pool runs without the
 * framework's kernel).
 */
#[Exclude]
class DriveAdmissionSlotRecords
{
    /** @var DriveAdmissionSlotRecord[] by slot index */
    protected array $recordsBySlotIndex = [];

    public function add(DriveAdmissionSlotRecord $record): void
    {
        $this->recordsBySlotIndex[$record->slotIndex] = $record;
    }

    public function replace(int $slotIndex, DriveAdmissionSlotRecord $record): void
    {
        $record->slotIndex = $slotIndex;
        $this->recordsBySlotIndex[$slotIndex] = $record;
    }

    /** @return DriveAdmissionSlotRecord[] */
    public function getElements(): array
    {
        return array_values($this->recordsBySlotIndex);
    }

    public function findFirstInState(string $state): ?DriveAdmissionSlotRecord
    {
        foreach ($this->recordsBySlotIndex as $record) {
            if ($record->state === $state) {
                return $record;
            }
        }
        return null;
    }

    public function findByAdmissionId(string $admissionId): ?DriveAdmissionSlotRecord
    {
        foreach ($this->recordsBySlotIndex as $record) {
            if ($admissionId !== '' && $record->admissionId === $admissionId && $record->state !== DriveAdmissionSlotFile::STATE_FREE) {
                return $record;
            }
        }
        return null;
    }

    public function countOccupied(): int
    {
        $occupiedCount = 0;
        foreach ($this->recordsBySlotIndex as $record) {
            $occupiedCount += $record->isOccupied() ? 1 : 0;
        }
        return $occupiedCount;
    }
}
