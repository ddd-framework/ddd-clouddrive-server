<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Derivatives;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivatives;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;

/**
 * @property DriveBlobDerivative[] $elements
 * @method DriveBlobDerivative[] getElements()
 * @method DriveBlobDerivative|null first()
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveBlobDerivatives::class)]
class DriveBlobDerivatives extends EntitySet
{
    use QueryOptionsTrait;

    public const string SERVICE_NAME = DriveBlobDerivativesService::class;

    /** The derivative of a blob of one kind, null without one */
    public function findByBlobIdAndKind(int $driveBlobId, string $kind): ?DriveBlobDerivative
    {
        foreach ($this->getElements() as $driveBlobDerivative) {
            if ((int)$driveBlobDerivative->driveBlobId === $driveBlobId && $driveBlobDerivative->kind === $kind) {
                return $driveBlobDerivative;
            }
        }
        return null;
    }
}
