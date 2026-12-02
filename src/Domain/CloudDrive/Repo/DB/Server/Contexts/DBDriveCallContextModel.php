<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Contexts;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'DriveCallContexts')]
class DBDriveCallContextModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'DriveCallContext';

	public const string TABLE_NAME = 'DriveCallContexts';

	public const string ENTITY_CLASS = 'DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallContext';

	#[ORM\Column(type: 'string')]
	public string $contextId;

	#[ORM\Column(type: 'string')]
	public string $jwsSha256;

	#[ORM\Column(type: 'string')]
	public string $jws;

	#[ORM\Column(type: 'datetime')]
	public DateTime $expiresAt;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	public int $id;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $created;

	#[ORM\Column(type: 'datetime')]
	public ?DateTime $updated;

}