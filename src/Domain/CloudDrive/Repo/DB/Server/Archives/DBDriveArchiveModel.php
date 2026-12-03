<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\DB\Server\Archives;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use DateTime;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;

#[ORM\Entity]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Table(name: 'DriveArchives')]
class DBDriveArchiveModel extends DoctrineModel
{
	public const string MODEL_ALIAS = 'DriveArchive';

	public const string TABLE_NAME = 'DriveArchives';

	public const string ENTITY_CLASS = 'DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchive';

	#[ORM\Column(type: 'integer')]
	public int $driveSpaceId;

	#[ORM\Column(type: 'string')]
	public string $hostId;

	#[ORM\Column(type: 'string')]
	public string $principalKey;

	#[ORM\Column(type: 'string')]
	public ?string $onBehalfOfPrincipalKey;

	#[ORM\Column(type: 'string')]
	public string $audience;

	#[ORM\Column(type: 'string')]
	public string $fileName;

	#[ORM\Column(type: 'string')]
	public ?string $entries;

	#[ORM\Column(type: 'string')]
	public ?string $skippedItems;

	#[ORM\Column(type: 'integer')]
	public ?int $fileCount = 0;

	#[ORM\Column(type: 'integer')]
	public ?int $folderCount = 0;

	#[ORM\Column(type: 'integer')]
	public ?int $totalBytes = 0;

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