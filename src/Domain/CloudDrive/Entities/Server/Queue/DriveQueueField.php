<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * One field of a queue message's flat schema ({@see DriveQueueSchema}): a scalar of a fixed type, or one flat object
 * whose fields are scalars again (never deeper). The queue codec writes and reads exactly the declared fields; an
 * unknown, missing or wrongly typed field refuses the row (docs/operations.md › Job queue).
 */
class DriveQueueField extends ValueObject
{
    public const string TYPE_INT = 'INT';

    public const string TYPE_STRING = 'STRING';

    public const string TYPE_BOOL = 'BOOL';

    /** A {@see DateTime}, written as `Y-m-d H:i:s` */
    public const string TYPE_DATETIME = 'DATETIME';

    /** One flat object of {@see $objectClassName}, built by the codec itself (never a class named by the data) */
    public const string TYPE_OBJECT = 'OBJECT';

    public const array SCALAR_TYPES = [self::TYPE_INT, self::TYPE_STRING, self::TYPE_BOOL, self::TYPE_DATETIME];

    /** The longest string a field may declare */
    public const int MAX_STRING_LENGTH = 4096;

    public string $name;

    /** @var string One of {@see SCALAR_TYPES} or {@see TYPE_OBJECT} */
    public string $type = self::TYPE_STRING;

    /** @var int|null The longest string in characters ({@see TYPE_STRING}) */
    public ?int $maxLength = null;

    public bool $isNullable = false;

    /** @var string|null The class of a {@see TYPE_OBJECT} field */
    public ?string $objectClassName = null;

    /** @var DriveQueueFields|null The scalar fields of a {@see TYPE_OBJECT} field */
    public ?DriveQueueFields $objectFields = null;

    public static function int(string $name, bool $isNullable = false): static
    {
        return static::create($name, self::TYPE_INT, null, $isNullable);
    }

    public static function string(string $name, int $maxLength, bool $isNullable = false): static
    {
        return static::create($name, self::TYPE_STRING, min($maxLength, self::MAX_STRING_LENGTH), $isNullable);
    }

    public static function bool(string $name): static
    {
        return static::create($name, self::TYPE_BOOL, null, false);
    }

    public static function dateTime(string $name, bool $isNullable = false): static
    {
        return static::create($name, self::TYPE_DATETIME, null, $isNullable);
    }

    /**
     * @param class-string $objectClassName
     */
    public static function object(string $name, string $objectClassName, DriveQueueFields $objectFields, bool $isNullable = false): static
    {
        $driveQueueField = static::create($name, self::TYPE_OBJECT, null, $isNullable);
        $driveQueueField->objectClassName = $objectClassName;
        $driveQueueField->objectFields = $objectFields;
        return $driveQueueField;
    }

    public static function create(string $name, string $type, ?int $maxLength, bool $isNullable): static
    {
        $driveQueueField = new static();
        $driveQueueField->name = $name;
        $driveQueueField->type = $type;
        $driveQueueField->maxLength = $maxLength;
        $driveQueueField->isNullable = $isNullable;
        return $driveQueueField;
    }

    /**
     * Whether a decoded JSON value fits this scalar field (an object field is checked by the codec field by field).
     */
    public function isValidScalarValue(mixed $value): bool
    {
        if ($value === null) {
            return $this->isNullable;
        }
        return match ($this->type) {
            self::TYPE_INT => is_int($value),
            self::TYPE_BOOL => is_bool($value),
            self::TYPE_STRING => is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= (int)$this->maxLength,
            self::TYPE_DATETIME => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) === 1,
            default => false,
        };
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->name);
    }
}
