<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'DriveIndexTasks')]
class DBDriveIndexTaskModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'DriveIndexTask';

	public const string TABLE_NAME = 'DriveIndexTasks';

	public const string ENTITY_CLASS = 'DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask';

	#[ORM\Column(type: 'integer')]
	public int $driveSpaceId;

	#[ORM\Column(type: 'integer')]
	public int $driveNodeId = 0;

	#[ORM\Column(type: 'string')]
	public string $scope = 'NODE';

	#[ORM\Column(type: 'string')]
	public string $state = 'PENDING';

	#[ORM\Column(type: 'integer')]
	public int $changeCount = 1;

	#[ORM\Column(type: 'integer')]
	public int $attempts = 0;

	#[ORM\Column(type: 'integer')]
	public int $priority = 0;

	#[ORM\Column(type: 'string')]
	public ?string $lastErrorCode;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $created;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $updated;

}