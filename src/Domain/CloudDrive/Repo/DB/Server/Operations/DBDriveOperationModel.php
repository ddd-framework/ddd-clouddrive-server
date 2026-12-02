<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Operations;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'DriveOperations')]
class DBDriveOperationModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'DriveOperation';

	public const string TABLE_NAME = 'DriveOperations';

	public const string ENTITY_CLASS = 'DDD\Domain\CloudDrive\Entities\Server\Operations\DriveOperation';

	#[ORM\Column(type: 'string')]
	public string $operationKey;

	#[ORM\Column(type: 'string')]
	public string $hostId;

	#[ORM\Column(type: 'string')]
	public string $requestHash;

	#[ORM\Column(type: 'string')]
	public string $state = 'RUNNING';

	#[ORM\Column(type: 'string')]
	public ?string $leaseToken;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $leaseExpiresAt;

	#[ORM\Column(type: 'integer')]
	public ?int $responseStatus;

	#[ORM\Column(type: 'string')]
	public ?string $resultKind;

	#[ORM\Column(type: 'string')]
	public ?string $resultIds;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $expiresAt;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $created;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $updated;

}