<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Kernel;

use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use PHPUnit\Framework\TestCase;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\Yaml\Yaml;

/**
 * One derived server class per client entity and set, mapped in config/services.yaml (id =
 * the client class, class = the server class). Class attributes are not inherited, so each server class repeats every
 * class attribute of its client class except LazyLoadRepo, which points into `Repo\DB\Server\`. What the server adds
 * on top is listed in SERVER_ONLY_ATTRIBUTES: it is what the client gets in its next release (or what stays server-only).
 */
class ServerEntityParityTest extends TestCase
{
    /** @var array<string, string[]> server class => descriptions of its extra class attributes */
    public const array SERVER_ONLY_ATTRIBUTES = [
        // the key a host finds its space by (K1/K2); pending client change: spaceKey on the client entity
        'DDD\Domain\CloudDrive\Entities\Server\Spaces\DriveSpace' => ['DatabaseIndex {"indexType":"UNIQUE INDEX","indexColumns":["spaceKey"]}'],
        // the gapless per-space sequence and the global feed cursor (docs/api.md 3.3); server-only columns
        'DDD\Domain\CloudDrive\Entities\Server\Changes\DriveChangeEvent' => [
            'DatabaseIndex {"indexType":"INDEX","indexColumns":["driveSpaceId","spaceSeq"]}',
            'DatabaseIndex {"indexType":"INDEX","indexColumns":["txid","id"]}',
        ],
        // the maintenance's pass over released blobs without a scan record (DriveMaintenanceService::scanReleasedBlobsWithoutScanRecord)
        // and the mark of single-PUT attempts the maintenance sweeps (DriveBlobsService::writeUploadContent); server-only
        'DDD\Domain\CloudDrive\Entities\Server\Blobs\DriveBlob' => [
            'DatabaseIndex {"indexType":"INDEX","indexColumns":["state","scanLimitBytes","id"]}',
            'DatabaseIndex {"indexType":"INDEX","indexColumns":["uploadAttemptsSweepAfter"]}',
        ],
        // the uploader filter of file lists and C18 (the creators of a space); server-only
        'DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode' => [
            'DatabaseIndex {"indexType":"FULLTEXT INDEX","indexColumns":["nameFolded"]}',
            'DatabaseIndex {"indexType":"INDEX","indexColumns":["driveSpaceId","createdByPrincipalKey"]}',
        ],
        // the staged-changes mark of every file list (DriveWorkingCopiesService::findNodeIdsWithStagedChanges); server-only
        'DDD\Domain\CloudDrive\Entities\Server\WorkingCopies\DriveWorkingCopyEntry' => ['DatabaseIndex {"indexType":"INDEX","indexColumns":["driveSpaceId","driveNodeId"]}'],
    ];

    /**
     * @return array<string, array{0: class-string, 1: class-string}>
     */
    public static function classPairs(): array
    {
        $services = Yaml::parseFile(dirname(__DIR__, 2) . '/config/services.yaml')['services'] ?? [];
        $classPairs = [];
        foreach ($services as $serviceId => $definition) {
            if (is_array($definition) && isset($definition['class']) && str_contains((string)$definition['class'], '\\Entities\\Server\\')) {
                $classPairs[(string)$serviceId] = [(string)$serviceId, (string)$definition['class']];
            }
        }
        return $classPairs;
    }

    public function testEveryPairIsMapped(): void
    {
        $this->assertGreaterThanOrEqual(16, count(static::classPairs()), 'the services.yaml class map is missing');
    }

    /**
     * @param class-string $clientClass
     * @param class-string $serverClass
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('classPairs')]
    public function testServerClassRepeatsTheClientsClassAttributes(string $clientClass, string $serverClass): void
    {
        $serverReflection = new ReflectionClass($serverClass);
        $this->assertTrue($serverReflection->isSubclassOf($clientClass), "$serverClass extends $clientClass");
        $clientAttributes = static::describeAttributes(new ReflectionClass($clientClass));
        $serverAttributes = static::describeAttributes($serverReflection);
        $this->assertSame([], array_values(array_diff($clientAttributes, $serverAttributes)), "$serverClass misses class attributes of $clientClass");
        $this->assertSame(
            self::SERVER_ONLY_ATTRIBUTES[$serverClass] ?? [],
            array_values(array_diff($serverAttributes, $clientAttributes)),
            "$serverClass adds class attributes: list them in SERVER_ONLY_ATTRIBUTES (and in the client change list)"
        );
        $lazyLoadRepos = $serverReflection->getAttributes(LazyLoadRepo::class);
        if ((new ReflectionClass($clientClass))->getAttributes(LazyLoadRepo::class) !== []) {
            $this->assertCount(1, $lazyLoadRepos, "$serverClass names its own repository");
            $this->assertStringContainsString('\\Repo\\DB\\Server\\', (string)($lazyLoadRepos[0]->getArguments()[1] ?? ''), "$serverClass loads through the server's repository");
        }
    }

    /**
     * @return string[] the class attributes except LazyLoadRepo, as `Name {arguments}`
     */
    protected static function describeAttributes(ReflectionClass $reflectionClass): array
    {
        $descriptions = [];
        foreach ($reflectionClass->getAttributes() as $reflectionAttribute) {
            if ($reflectionAttribute->getName() === LazyLoadRepo::class) {
                continue;
            }
            $descriptions[] = static::describeAttribute($reflectionAttribute);
        }
        sort($descriptions);
        return $descriptions;
    }

    protected static function describeAttribute(ReflectionAttribute $reflectionAttribute): string
    {
        $shortName = substr($reflectionAttribute->getName(), (int)strrpos($reflectionAttribute->getName(), '\\') + 1);
        return $shortName . ' ' . json_encode($reflectionAttribute->getArguments());
    }
}
