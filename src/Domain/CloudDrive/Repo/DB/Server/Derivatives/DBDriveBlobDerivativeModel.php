<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'DriveBlobDerivatives')]
class DBDriveBlobDerivativeModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'DriveBlobDerivative';

	public const string TABLE_NAME = 'DriveBlobDerivatives';

	public const string ENTITY_CLASS = 'DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative';

	#[ORM\Column(type: 'integer')]
	public int $driveSpaceId;

	#[ORM\Column(type: 'integer')]
	public int $driveBlobId;

	#[ORM\Column(type: 'string')]
	public string $kind;

	#[ORM\Column(type: 'string')]
	public string $variant = 'webp';

	#[ORM\Column(type: 'string')]
	public string $state = 'PENDING';

	#[ORM\Column(type: 'string')]
	public ?string $contentType;

	#[ORM\Column(type: 'integer')]
	public ?int $byteSize;

	#[ORM\Column(type: 'integer')]
	public ?int $width;

	#[ORM\Column(type: 'integer')]
	public ?int $height;

	#[ORM\Column(type: 'integer')]
	public ?int $pageCount;

	#[ORM\Column(type: 'string')]
	public ?string $storageKey;

	#[ORM\Column(type: 'string')]
	public ?string $sha256;

	#[ORM\Column(type: 'string')]
	public ?string $placeholder;

	#[ORM\Column(type: 'integer')]
	public ?int $generatorVersion;

	#[ORM\Column(type: 'integer')]
	public ?int $priority = 0;

	#[ORM\Column(type: 'integer')]
	public ?int $attempts = 0;

	#[ORM\Column(type: 'string')]
	public ?string $failureReasonCode;

	#[ORM\Column(type: 'string')]
	public ?string $failureDetail;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $failedAt;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $created;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $updated;

}