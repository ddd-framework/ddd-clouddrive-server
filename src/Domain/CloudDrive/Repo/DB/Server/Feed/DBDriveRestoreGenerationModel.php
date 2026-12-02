<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Feed;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'DriveRestoreGenerations')]
class DBDriveRestoreGenerationModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'DriveRestoreGeneration';

	public const string TABLE_NAME = 'DriveRestoreGenerations';

	public const string ENTITY_CLASS = 'DDD\Domain\CloudDrive\Entities\Server\Feed\DriveRestoreGeneration';

	#[ORM\Column(type: 'integer')]
	public int $restoreGeneration;

	#[ORM\Column(type: 'string')]
	public ?string $reason;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $created;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $updated;

}