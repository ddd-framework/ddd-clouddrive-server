<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueField;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueFields;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestBlobMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveDeriveBlobMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveOfficeRenditionMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveQueueMessageInterface;
use DDD\Domain\CloudDrive\MessageHandlers\DriveSpaceTransferMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveDeriveTextMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIndexTaskMessage;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use DateTimeInterface;
use JsonException;
use LogicException;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\Serialization\MessageTypeAwareSerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;

/**
 * The JSON codec of the drive's job queue, wrapped by Symfony's `SigningSerializer` ({@see DriveQueueSerializer}):
 * no PHP unserialization, no DDD hydration (`setPropertiesFromObject()` would build any subclass a row names), no class
 * taken from the data. A message is exactly one of {@see MESSAGE_CLASSES} and travels as the fields of its flat
 * schema ({@see DriveQueueMessageInterface::getQueueSchema()}); headers carry the allowlisted stamps of
 * {@see STAMP_CLASSES}, each with its own flat shape, under `X-Message-Stamp-<class>` (covered by the MAC). Any other
 * stamp is dropped on encode and on decode — a `DriveTenant*` stamp a row brings never reaches a handler. An unknown,
 * missing or wrongly typed field refuses the row ({@see DriveQueueRowRefusedException::REASON_DECODE_REFUSED}).
 */
#[Exclude]
class DriveQueueJsonCodec implements SerializerInterface, MessageTypeAwareSerializerInterface
{
    /** @var class-string<DriveQueueMessageInterface>[] The only message classes the drive's queue carries */
    public const array MESSAGE_CLASSES = [
        DriveIngestVersionMessage::class,
        DriveIngestBlobMessage::class,
        DriveOfficeRenditionMessage::class,
        DriveSpaceTransferMessage::class,
        DriveDeriveBlobMessage::class,
        DriveDeriveTextMessage::class,
        DriveIndexTaskMessage::class,
    ];

    /** @var class-string<StampInterface>[] The only stamps a row carries */
    public const array STAMP_CLASSES = [
        DelayStamp::class,
        RedeliveryStamp::class,
        SentToFailureTransportStamp::class,
        ErrorDetailsStamp::class,
        DriveMessageIdentityStamp::class,
        DriveIngestDispatchStamp::class,
        DriveIngestWithoutScanStamp::class,
    ];

    /**
     * @var array<class-string<DriveQueueMessageInterface>, string[]> The work queues a message class may be fetched from:
     * `queue_name` is not covered by the MAC, so a holder of the database credentials could otherwise move a signed job
     * to the consumers of another queue (a rendition into an ingest pod, outside the render pods' NetworkPolicy)
     */
    public const array QUEUE_NAMES_BY_MESSAGE_CLASS = [
        DriveIngestVersionMessage::class => ['drive_ingest', 'drive_ingest_bulk'],
        DriveIngestBlobMessage::class => ['drive_ingest'],
        DriveOfficeRenditionMessage::class => ['drive_render'],
        DriveSpaceTransferMessage::class => ['drive_transfer'],
        DriveDeriveBlobMessage::class => ['drive_render'],
        DriveDeriveTextMessage::class => ['drive_derive'],
        DriveIndexTaskMessage::class => ['drive_index'],
    ];

    public const string STAMP_HEADER_PREFIX = 'X-Message-Stamp-';

    public const string TYPE_HEADER = 'type';

    public const string CONTENT_TYPE_HEADER = 'Content-Type';

    public const string CONTENT_TYPE = 'application/vnd.clouddrive.queue+json; version=1';

    /** An exception message of an ErrorDetailsStamp is cut to this many characters */
    public const int MAX_ERROR_MESSAGE_LENGTH = 1024;

    /** The JSON of a row is at most this deep (a message with one flat object, a stamp) */
    public const int MAX_JSON_DEPTH = 4;

    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();
        if (!static::isQueueMessageClass($message::class)) {
            throw new LogicException(sprintf('The drive queue carries only %s, not %s.', implode(', ', self::MESSAGE_CLASSES), $message::class));
        }
        /** @var DriveQueueMessageInterface $message */
        $headers = [self::TYPE_HEADER => $message::class, self::CONTENT_TYPE_HEADER => self::CONTENT_TYPE];
        // the dispatch of an ingest job travels as a stamp, not a field: a consumer of an earlier release drops it
        $envelope = $envelope->withoutAll(DriveIngestDispatchStamp::class);
        $ingestDispatchedAt = property_exists($message, 'ingestDispatchedAt') ? $message->ingestDispatchedAt : null;
        if ($ingestDispatchedAt !== null) {
            // a value outside the stamp's shape is refused, never sent without it (its completion would mark any dispatch)
            if (!is_string($ingestDispatchedAt) || preg_match(DriveIngestDispatchStamp::DISPATCHED_AT_PATTERN, $ingestDispatchedAt) !== 1) {
                throw new LogicException(sprintf('The dispatch stamp of %s is no Y-m-d H:i:s value.', $message::class));
            }
            $envelope = $envelope->with(new DriveIngestDispatchStamp($ingestDispatchedAt));
        }
        // a release without the scan travels as a stamp too: a consumer of an earlier release drops it and scans
        $envelope = $envelope->withoutAll(DriveIngestWithoutScanStamp::class);
        if ($message instanceof DriveIngestBlobMessage && $message->isScanned === false) {
            $envelope = $envelope->with(new DriveIngestWithoutScanStamp(false));
        }
        foreach (self::STAMP_CLASSES as $stampClass) {
            $stamp = $envelope->last($stampClass);
            if ($stamp !== null) {
                $headers[self::STAMP_HEADER_PREFIX . $stampClass] = $this->encodeJson($this->buildStampValues($stamp));
            }
        }
        return [
            'body' => $this->encodeJson($this->buildFieldValues($message, $message::getQueueSchema()->fields)),
            'headers' => $headers,
        ];
    }

    /**
     * @throws DriveQueueRowRefusedException
     */
    public function decode(array $encodedEnvelope): Envelope
    {
        $messageClass = $this->getMessageType($encodedEnvelope);
        if ($messageClass === null) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, 'the type is not a drive queue message');
        }
        $body = $encodedEnvelope['body'] ?? null;
        if (!is_string($body)) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, 'no body');
        }
        /** @var class-string<DriveQueueMessageInterface> $messageClass */
        $message = (new ReflectionClass($messageClass))->newInstanceWithoutConstructor();
        $this->applyFieldValues($message, $messageClass::getQueueSchema()->fields, $this->decodeJsonObject($body, 'body'), 'body');
        $stamps = [];
        foreach ($encodedEnvelope['headers'] ?? [] as $headerName => $headerValue) {
            if (!is_string($headerName) || !str_starts_with($headerName, self::STAMP_HEADER_PREFIX)) {
                continue;
            }
            $stampClass = substr($headerName, strlen(self::STAMP_HEADER_PREFIX));
            if (!in_array($stampClass, self::STAMP_CLASSES, true)) {
                // a stamp outside the allowlist (a DriveTenant* stamp, anything a row brings) is dropped unread
                continue;
            }
            if (!is_string($headerValue)) {
                throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, "stamp {$stampClass} is no string");
            }
            $stamp = $this->buildStamp($stampClass, $this->decodeJsonObject($headerValue, $stampClass));
            if ($stamp instanceof DriveIngestDispatchStamp && property_exists($message, 'ingestDispatchedAt')) {
                // a job of an earlier release has none: its property stays null (its completion stamps as before)
                $message->ingestDispatchedAt = $stamp->ingestDispatchedAt;
            }
            if ($stamp instanceof DriveIngestWithoutScanStamp && $message instanceof DriveIngestBlobMessage) {
                // only a job of K11 for a blob without a version is ever released without the scan
                $message->isScanned = $stamp->isScanned;
            }
            $stamps[] = $stamp;
        }
        return new Envelope($message, $stamps);
    }

    public function getMessageType(array $encodedEnvelope): ?string
    {
        $messageClass = $encodedEnvelope['headers'][self::TYPE_HEADER] ?? null;
        return is_string($messageClass) && static::isQueueMessageClass($messageClass) ? $messageClass : null;
    }

    public static function isQueueMessageClass(string $messageClass): bool
    {
        return in_array($messageClass, self::MESSAGE_CLASSES, true);
    }

    /**
     * The queue a failed drive job goes back to: the transport it failed on (when that queue takes its class), else
     * the queue of its class (a bulk ingest: drive_ingest_bulk); null for a message that is no drive job.
     */
    public static function findQueueOfFailedEnvelope(Envelope $envelope): ?string
    {
        $message = $envelope->getMessage();
        $queueNames = self::QUEUE_NAMES_BY_MESSAGE_CLASS[$message::class] ?? null;
        if ($queueNames === null) {
            return null;
        }
        $originalReceiverName = $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName();
        if (is_string($originalReceiverName) && in_array($originalReceiverName, $queueNames, true)) {
            return $originalReceiverName;
        }
        if ($message instanceof DriveIngestVersionMessage && $message->isBulk && in_array('drive_ingest_bulk', $queueNames, true)) {
            return 'drive_ingest_bulk';
        }
        return $queueNames[0];
    }

    /**
     * Whether a message class may be fetched from a queue ({@see QUEUE_NAMES_BY_MESSAGE_CLASS}); a queue that is none of
     * the drive's work queues (a host's own transport, the failed queue) and a class that is no drive message (which the
     * drive serializer never decodes) are not restricted here.
     */
    public static function isMessageClassOfQueue(string $messageClass, string $queueName): bool
    {
        if (!isset(self::QUEUE_NAMES_BY_MESSAGE_CLASS[$messageClass]) || !in_array($queueName, array_merge(...array_values(self::QUEUE_NAMES_BY_MESSAGE_CLASS)), true)) {
            return true;
        }
        return in_array($queueName, self::QUEUE_NAMES_BY_MESSAGE_CLASS[$messageClass], true);
    }

    /**
     * @return array<string, mixed> the values of the fields, by name (method-local wire shape)
     */
    protected function buildFieldValues(object $object, DriveQueueFields $driveQueueFields): array
    {
        $fieldValues = [];
        foreach ($driveQueueFields->getElements() as $driveQueueField) {
            $value = $this->readPropertyValue($object, $driveQueueField->name);
            if ($value === null) {
                $fieldValues[$driveQueueField->name] = null;
                continue;
            }
            $fieldValues[$driveQueueField->name] = match ($driveQueueField->type) {
                DriveQueueField::TYPE_DATETIME => $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string)$value,
                DriveQueueField::TYPE_OBJECT => $value instanceof $driveQueueField->objectClassName
                    ? $this->buildFieldValues($value, $driveQueueField->objectFields ?? new DriveQueueFields())
                    : throw new LogicException("Field {$driveQueueField->name} holds no {$driveQueueField->objectClassName}."),
                default => $value,
            };
            if ($driveQueueField->type !== DriveQueueField::TYPE_OBJECT && !$driveQueueField->isValidScalarValue($fieldValues[$driveQueueField->name])) {
                throw new LogicException(sprintf('Field %s of %s does not fit its queue schema (%s).', $driveQueueField->name, $object::class, $driveQueueField->type));
            }
        }
        return $fieldValues;
    }

    /**
     * @param array<string, mixed> $values the decoded JSON object
     * @throws DriveQueueRowRefusedException
     */
    protected function applyFieldValues(object $object, DriveQueueFields $driveQueueFields, array $values, string $context): void
    {
        $fieldNames = $driveQueueFields->getFieldNames();
        $valueNames = array_keys($values);
        if (count($valueNames) !== count($fieldNames) || array_diff($fieldNames, $valueNames) !== [] || array_diff($valueNames, $fieldNames) !== []) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, "{$context}: the fields differ from the schema");
        }
        foreach ($driveQueueFields->getElements() as $driveQueueField) {
            $value = $values[$driveQueueField->name];
            if ($driveQueueField->type === DriveQueueField::TYPE_OBJECT) {
                if ($value === null && $driveQueueField->isNullable) {
                    $object->{$driveQueueField->name} = null;
                    continue;
                }
                if (!is_array($value) || array_is_list($value) && $value !== []) {
                    throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, "{$context}: {$driveQueueField->name} is no object");
                }
                $objectClassName = (string)$driveQueueField->objectClassName;
                $nestedObject = new $objectClassName();
                $this->applyFieldValues($nestedObject, $driveQueueField->objectFields ?? new DriveQueueFields(), $value, "{$context}.{$driveQueueField->name}");
                $object->{$driveQueueField->name} = $nestedObject;
                continue;
            }
            if (!$driveQueueField->isValidScalarValue($value)) {
                throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, "{$context}: {$driveQueueField->name} is no {$driveQueueField->type}");
            }
            if ($driveQueueField->type === DriveQueueField::TYPE_DATETIME && $value !== null) {
                $value = DateTime::fromString($value, 'Y-m-d H:i:s');
                if (!$value instanceof DateTime) {
                    throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, "{$context}: {$driveQueueField->name} is no date-time");
                }
            }
            $object->{$driveQueueField->name} = $value;
        }
    }

    /**
     * @return array<string, mixed> the flat values of an allowlisted stamp
     */
    protected function buildStampValues(StampInterface $stamp): array
    {
        return match (true) {
            $stamp instanceof DelayStamp => ['delay' => $stamp->getDelay()],
            $stamp instanceof RedeliveryStamp => ['retryCount' => $stamp->getRetryCount(), 'redeliveredAt' => $stamp->getRedeliveredAt()->getTimestamp()],
            $stamp instanceof SentToFailureTransportStamp => ['originalReceiverName' => $stamp->getOriginalReceiverName()],
            $stamp instanceof ErrorDetailsStamp => [
                'exceptionClass' => mb_substr($stamp->getExceptionClass(), 0, 255),
                'exceptionCode' => (string)$stamp->getExceptionCode(),
                'exceptionMessage' => mb_substr($stamp->getExceptionMessage(), 0, self::MAX_ERROR_MESSAGE_LENGTH),
            ],
            $stamp instanceof DriveIngestDispatchStamp => ['ingestDispatchedAt' => $stamp->ingestDispatchedAt],
            $stamp instanceof DriveIngestWithoutScanStamp => ['isScanned' => $stamp->isScanned],
            $stamp instanceof DriveMessageIdentityStamp => [
                'uuid' => $stamp->uuid,
                'originUuid' => $stamp->originUuid,
                'sentAt' => $stamp->sentAt,
                'keyId' => $stamp->keyId,
            ],
            default => throw new LogicException('Not a queue stamp: ' . $stamp::class),
        };
    }

    /**
     * @param array<string, mixed> $values
     * @throws DriveQueueRowRefusedException
     */
    protected function buildStamp(string $stampClass, array $values): StampInterface
    {
        $isInt = static fn (string $name): bool => is_int($values[$name] ?? null);
        $isString = static fn (string $name, int $maxLength): bool => is_string($values[$name] ?? null) && mb_strlen($values[$name]) <= $maxLength;
        $expectKeys = static function (string ...$names) use ($values, $stampClass): void {
            $valueNames = array_keys($values);
            sort($valueNames);
            sort($names);
            if ($valueNames !== $names) {
                throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, "stamp {$stampClass}: the fields differ from its shape");
            }
        };
        $refuse = static fn (): never => throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, "stamp {$stampClass}: a field has the wrong type");
        switch ($stampClass) {
            case DelayStamp::class:
                $expectKeys('delay');
                return $isInt('delay') ? new DelayStamp($values['delay']) : $refuse();
            case RedeliveryStamp::class:
                $expectKeys('retryCount', 'redeliveredAt');
                return $isInt('retryCount') && $isInt('redeliveredAt')
                    ? new RedeliveryStamp($values['retryCount'], DateTime::fromTimestamp($values['redeliveredAt']))
                    : $refuse();
            case SentToFailureTransportStamp::class:
                $expectKeys('originalReceiverName');
                return $isString('originalReceiverName', 64) ? new SentToFailureTransportStamp($values['originalReceiverName']) : $refuse();
            case ErrorDetailsStamp::class:
                $expectKeys('exceptionClass', 'exceptionCode', 'exceptionMessage');
                return $isString('exceptionClass', 255) && $isString('exceptionCode', 64) && $isString('exceptionMessage', self::MAX_ERROR_MESSAGE_LENGTH)
                    ? new ErrorDetailsStamp($values['exceptionClass'], $values['exceptionCode'], $values['exceptionMessage'])
                    : $refuse();
            case DriveIngestDispatchStamp::class:
                $expectKeys('ingestDispatchedAt');
                return $isString('ingestDispatchedAt', 19) && preg_match(DriveIngestDispatchStamp::DISPATCHED_AT_PATTERN, $values['ingestDispatchedAt']) === 1
                    ? new DriveIngestDispatchStamp($values['ingestDispatchedAt'])
                    : $refuse();
            case DriveIngestWithoutScanStamp::class:
                $expectKeys('isScanned');
                return is_bool($values['isScanned'] ?? null) ? new DriveIngestWithoutScanStamp($values['isScanned']) : $refuse();
            case DriveMessageIdentityStamp::class:
                $expectKeys('uuid', 'originUuid', 'sentAt', 'keyId');
                return DriveMessageIdentityStamp::isUuid($values['uuid']) && DriveMessageIdentityStamp::isUuid($values['originUuid'])
                    && $isInt('sentAt') && $isString('keyId', 64)
                    ? new DriveMessageIdentityStamp($values['uuid'], $values['originUuid'], $values['sentAt'], $values['keyId'])
                    : $refuse();
        }
        $refuse();
    }

    protected function readPropertyValue(object $object, string $propertyName): mixed
    {
        if (!property_exists($object, $propertyName)) {
            throw new LogicException(sprintf('%s has no property %s of its queue schema.', $object::class, $propertyName));
        }
        $reflectionProperty = new ReflectionProperty($object, $propertyName);
        return $reflectionProperty->isInitialized($object) ? $reflectionProperty->getValue($object) : null;
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function encodeJson(array $values): string
    {
        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, mixed>
     * @throws DriveQueueRowRefusedException
     */
    protected function decodeJsonObject(string $json, string $context): array
    {
        try {
            $decoded = json_decode($json, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $jsonException) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, "{$context}: malformed JSON", $jsonException);
        } catch (Throwable $throwable) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, "{$context}: unreadable", $throwable);
        }
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, "{$context}: no JSON object");
        }
        return $decoded;
    }
}
