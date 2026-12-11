<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageDispatchOrigin;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Throwable;

/**
 * Reads a row of 1.0.x (Symfony's PHP serializer: `addslashes(serialize($envelope))`, base64 when not UTF-8) for the
 * one-off conversion `app:drive:queue:resign` only — never in a consumer. `unserialize()` runs with an allow-list of
 * {@see ALLOWED_CLASSES}: any other class becomes an inert `__PHP_Incomplete_Class` (no constructor, no magic method
 * of it runs). The result keeps the message (one of the three drive message classes, checked exactly) and the
 * allowlisted stamps of the queue codec; the rest is dropped.
 */
#[Exclude]
class DriveQueueLegacyRowDecoder
{
    /** @var class-string[] */
    public const array ALLOWED_CLASSES = [
        Envelope::class,
        ...DriveQueueJsonCodec::MESSAGE_CLASSES,
        AppMessageDispatchOrigin::class,
        DateTime::class,
        \DateTime::class,
        DateTimeImmutable::class,
        DateTimeZone::class,
        DelayStamp::class,
        RedeliveryStamp::class,
        SentToFailureTransportStamp::class,
        ErrorDetailsStamp::class,
        FlattenException::class,
        HandledStamp::class,
        BusNameStamp::class,
        TransportNamesStamp::class,
    ];

    /** The largest legacy body read (the 1.0.x rows are a few KiB) */
    public const int MAX_LEGACY_BODY_BYTES = 1024 * 1024;

    /**
     * @throws DriveQueueRowRefusedException when the body is no 1.0.x envelope of a drive message
     */
    public function decodeLegacyBody(string $body): Envelope
    {
        if (strlen($body) > self::MAX_LEGACY_BODY_BYTES) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_OVERSIZED, 'legacy body of ' . strlen($body) . ' bytes');
        }
        if (!str_ends_with($body, '}')) {
            $decodedBody = base64_decode($body, true);
            if ($decodedBody === false) {
                throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, 'legacy body neither serialized nor base64');
            }
            $body = $decodedBody;
        }
        try {
            $envelope = unserialize(stripslashes($body), ['allowed_classes' => self::ALLOWED_CLASSES, 'max_depth' => 16]);
        } catch (Throwable $throwable) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, 'legacy body does not unserialize: ' . $throwable->getMessage(), $throwable);
        }
        if (!$envelope instanceof Envelope || !in_array($envelope->getMessage()::class, DriveQueueJsonCodec::MESSAGE_CLASSES, true)) {
            throw DriveQueueRowRefusedException::withReason(DriveQueueRowRefusedException::REASON_DECODE_REFUSED, 'legacy body is no envelope of a drive message');
        }
        $stamps = [];
        foreach (DriveQueueJsonCodec::STAMP_CLASSES as $stampClass) {
            $stamp = $envelope->last($stampClass);
            if ($stamp !== null && $stamp::class === $stampClass) {
                $stamps[] = $stamp;
            }
        }
        return new Envelope($envelope->getMessage(), $stamps);
    }
}
