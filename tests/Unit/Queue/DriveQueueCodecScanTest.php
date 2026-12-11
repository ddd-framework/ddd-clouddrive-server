<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Queue;

use DDD\Domain\CloudDrive\MessageHandlers\DriveQueueMessageInterface;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueJsonCodec;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueLegacyRowDecoder;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Symfony\Component\Yaml\Yaml;

/**
 * The scans of D1 (docs/operations.md › Job queue): no `unserialize()` in the package outside the one-off legacy
 * conversion, every drive transport names the queue serializer, every message of the drive's queue has a flat schema
 * whose fields are its properties, and no message class is missing from the codec's list.
 */
class DriveQueueCodecScanTest extends TestCase
{
    public const string MESSENGER_CONFIG_PATH = 'app/config/symfony/default/packages/messenger.yaml';

    public function testNoUnserializeOutsideTheLegacyConversion(): void
    {
        $allowedFile = (new ReflectionClass(DriveQueueLegacyRowDecoder::class))->getFileName();
        $offendingFiles = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(static::getPackageRoot() . '/src')) as $file) {
            if ($file->getExtension() !== 'php' || $file->getRealPath() === $allowedFile) {
                continue;
            }
            if (preg_match('/\bunserialize\s*\(/', (string)file_get_contents($file->getPathname())) === 1) {
                $offendingFiles[] = $file->getPathname();
            }
        }
        $this->assertSame([], $offendingFiles);
    }

    public function testEveryDriveTransportUsesTheQueueSerializer(): void
    {
        $messengerConfig = Yaml::parseFile(static::getPackageRoot() . '/' . self::MESSENGER_CONFIG_PATH)['framework']['messenger'];
        $this->assertSame(DriveQueueSerializer::class, $messengerConfig['serializer']['default_serializer'] ?? null);
        $driveTransportCount = 0;
        foreach ($messengerConfig['transports'] as $transportName => $transportConfig) {
            $dsn = is_array($transportConfig) ? (string)($transportConfig['dsn'] ?? '') : (string)$transportConfig;
            if (!str_starts_with($dsn, 'drive-doctrine://')) {
                continue;
            }
            $driveTransportCount++;
            $this->assertSame(DriveQueueSerializer::class, is_array($transportConfig) ? ($transportConfig['serializer'] ?? null) : null, "transport {$transportName}");
        }
        $this->assertSame(5, $driveTransportCount);
        foreach (array_keys($messengerConfig['routing']) as $routedMessageClass) {
            $this->assertContains($routedMessageClass, DriveQueueJsonCodec::MESSAGE_CLASSES, 'a routed message travels in the codec');
        }
    }

    public function testEveryQueueMessageHasAFlatSchemaOfItsOwnProperties(): void
    {
        foreach (glob(static::getPackageRoot() . '/src/Domain/CloudDrive/MessageHandlers/*Message.php') as $messageFile) {
            $messageClass = 'DDD\\Domain\\CloudDrive\\MessageHandlers\\' . basename($messageFile, '.php');
            $this->assertContains($messageClass, DriveQueueJsonCodec::MESSAGE_CLASSES, 'every message of the package is in the codec\'s list');
        }
        foreach (DriveQueueJsonCodec::MESSAGE_CLASSES as $messageClass) {
            $this->assertTrue(is_subclass_of($messageClass, DriveQueueMessageInterface::class), $messageClass);
            $driveQueueSchema = $messageClass::getQueueSchema();
            $this->assertSame($messageClass, $driveQueueSchema->messageClassName);
            foreach ($driveQueueSchema->fields->getElements() as $driveQueueField) {
                $this->assertTrue(property_exists($messageClass, $driveQueueField->name), "{$messageClass}::{$driveQueueField->name}");
                foreach ($driveQueueField->objectFields?->getElements() ?? [] as $objectField) {
                    $this->assertNull($objectField->objectFields, 'an object field holds scalars only (flat)');
                }
            }
        }
    }

    protected static function getPackageRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
