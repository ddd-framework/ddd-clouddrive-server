<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Transfers;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'DriveTransfers')]
class DBDriveTransferModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'DriveTransfer';

	public const string TABLE_NAME = 'DriveTransfers';

	public const string ENTITY_CLASS = 'DDD\Domain\CloudDrive\Entities\Server\Transfers\DriveTransfer';

	#[ORM\Column(type: 'integer')]
	public int $sourceDriveSpaceId;

	#[ORM\Column(type: 'integer')]
	public int $targetDriveSpaceId;

	#[ORM\Column(type: 'integer')]
	public ?int $targetFolderNodeId;

	#[ORM\Column(type: 'string')]
	public ?string $driveNodeIdsJson;

	#[ORM\Column(type: 'string')]
	public string $state = 'QUEUED';

	#[ORM\Column(type: 'string')]
	public ?string $resultJson;

	#[ORM\Column(type: 'string')]
	public ?string $principalKey;

	#[ORM\Column(type: 'string')]
	public ?string $onBehalfOfPrincipalKey;

	#[ORM\Column(type: 'string')]
	public ?string $audience;

	#[ORM\Column(type: 'string')]
	public ?string $failureReason;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $preparedAt;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $finalizedAt;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $created;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $updated;

}