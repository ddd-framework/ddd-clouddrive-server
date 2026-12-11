<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageDispatchOrigin;
use DDD\Domain\Base\Entities\ValueObject;

/**
 * The flat queue schema of one drive message class (docs/operations.md › Job queue): the fields the codec writes and
 * reads, nothing else. The common part (the dispatch origin of every AppMessage, the job's principal context) comes
 * from {@see forDriveJob()}; a message adds its own scalars.
 */
class DriveQueueSchema extends ValueObject
{
    public const int PRINCIPAL_KEY_MAX_LENGTH = 255;

    public const int PATH_MAX_LENGTH = 1024;

    public const int NAME_MAX_LENGTH = 255;

    /** @var class-string The message class the schema describes */
    public string $messageClassName;

    public DriveQueueFields $fields;

    /**
     * The schema of a drive job: the AppMessage's dispatch values and the job context
     * ({@see \DDD\Domain\CloudDrive\MessageHandlers\DriveJobContextTrait}) plus the message's own fields.
     *
     * @param class-string $messageClassName
     */
    public static function forDriveJob(string $messageClassName, DriveQueueField ...$messageFields): static
    {
        $driveQueueSchema = new static();
        $driveQueueSchema->messageClassName = $messageClassName;
        $dispatchOriginFields = DriveQueueFields::fromFields(
            DriveQueueField::dateTime('dispatchedAt', true),
            DriveQueueField::string('route', self::NAME_MAX_LENGTH, true),
            DriveQueueField::string('command', self::NAME_MAX_LENGTH, true)
        );
        $driveQueueSchema->fields = DriveQueueFields::fromFields(
            DriveQueueField::int('accountId', true),
            DriveQueueField::string('tempDirFileName', self::NAME_MAX_LENGTH, true),
            DriveQueueField::string('dispatchedFromWorkspaceDir', self::PATH_MAX_LENGTH, true),
            DriveQueueField::string('dispatchedFromEnvironment', self::NAME_MAX_LENGTH, true),
            DriveQueueField::object('dispatchOrigin', AppMessageDispatchOrigin::class, $dispatchOriginFields, true),
            DriveQueueField::string('principalKey', self::PRINCIPAL_KEY_MAX_LENGTH, true),
            DriveQueueField::string('onBehalfOfPrincipalKey', self::PRINCIPAL_KEY_MAX_LENGTH, true),
            DriveQueueField::string('audience', 64),
            ...$messageFields
        );
        return $driveQueueSchema;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->messageClassName);
    }
}
