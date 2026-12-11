<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Queue;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageDispatchOrigin;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveOfficeRenditionMessage;
use DDD\Domain\CloudDrive\MessageHandlers\DriveSpaceTransferMessage;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueJsonCodec;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Domain\CloudDrive\Services\Server\DriveContentTokensService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Modules\CloudDriveServer\Exceptions\DriveQueueRowRefusedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use RuntimeException;

/**
 * The job queue's codec (D1; docs/operations.md › Job queue): flat schemas, a new identity per send, the MAC over body,
 * type and stamps, size first, no class from the data, legacy rows refused unread.
 */
class DriveQueueCodecTest extends TestCase
{
    protected ?string $previousSecrets = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousSecrets = $_SERVER[DriveContentTokensService::SECRET_ENV_NAME] ?? null;
    }

    protected function tearDown(): void
    {
        $this->setSecrets((string)$this->previousSecrets);
        parent::tearDown();
    }

    public function testEveryMessageRoundTripsThroughItsFlatSchema(): void
    {
        $driveIngestVersionMessage = new DriveIngestVersionMessage(41, true, 'wc-key', true);
        $driveIngestVersionMessage->dispatchOrigin = new AppMessageDispatchOrigin();
        $driveIngestVersionMessage->dispatchOrigin->dispatchedAt = DateTime::fromString('2026-12-11 10:00:00', 'Y-m-d H:i:s');
        $driveIngestVersionMessage->dispatchOrigin->command = 'app:drive:maintain';
        $driveIngestVersionMessage->principalKey = 'account:7';
        $driveOfficeRenditionMessage = new DriveOfficeRenditionMessage(5);
        $driveOfficeRenditionMessage->driveBlobId = 6;
        $driveOfficeRenditionMessage->fileName = 'Bericht über Ä.docx';
        foreach ([$driveIngestVersionMessage, $driveOfficeRenditionMessage, new DriveSpaceTransferMessage(9)] as $message) {
            $driveQueueSerializer = new DriveQueueSerializer();
            $decodedEnvelope = $driveQueueSerializer->decode($driveQueueSerializer->encode(new Envelope($message)));
            $decodedMessage = $decodedEnvelope->getMessage();
            $this->assertSame($message::class, $decodedMessage::class);
            foreach ($message::getQueueSchema()->fields->getFieldNames() as $fieldName) {
                $this->assertEquals(static::readFieldValue($message, $fieldName), static::readFieldValue($decodedMessage, $fieldName), $message::class . '::' . $fieldName);
            }
        }
    }

    public function testEachSendGetsANewUuidAndARetryKeepsItsOrigin(): void
    {
        $driveQueueSerializer = new DriveQueueSerializer();
        $firstRow = $driveQueueSerializer->encode(new Envelope(new DriveSpaceTransferMessage(1)));
        $firstIdentity = $driveQueueSerializer->decode($firstRow)->last(DriveMessageIdentityStamp::class);
        $this->assertSame($firstIdentity->uuid, $firstIdentity->originUuid, 'a first send is its own origin');
        // Messenger's retry sends the received envelope again with its stamps
        $retryRow = $driveQueueSerializer->encode($driveQueueSerializer->decode($firstRow)->with(new RedeliveryStamp(1), new DelayStamp(10000)));
        $retryEnvelope = $driveQueueSerializer->decode($retryRow);
        $retryIdentity = $retryEnvelope->last(DriveMessageIdentityStamp::class);
        $this->assertNotSame($firstIdentity->uuid, $retryIdentity->uuid);
        $this->assertSame($firstIdentity->originUuid, $retryIdentity->originUuid);
        $this->assertCount(1, $retryEnvelope->all(DriveMessageIdentityStamp::class));
        $this->assertSame(1, $retryEnvelope->last(RedeliveryStamp::class)?->getRetryCount());
    }

    public function testOnlyAllowlistedStampsTravel(): void
    {
        $driveQueueSerializer = new DriveQueueSerializer();
        $row = $driveQueueSerializer->encode(new Envelope(new DriveSpaceTransferMessage(1), [
            new BusNameStamp('messenger.bus.default'),
            new SentToFailureTransportStamp('drive_transfer'),
            new ErrorDetailsStamp(RuntimeException::class, 3, 'boom'),
        ]));
        $this->assertArrayNotHasKey(DriveQueueJsonCodec::STAMP_HEADER_PREFIX . BusNameStamp::class, $row['headers']);
        $envelope = $driveQueueSerializer->decode($row);
        $this->assertSame('drive_transfer', $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
        $this->assertSame('boom', $envelope->last(ErrorDetailsStamp::class)?->getExceptionMessage());
        $this->assertNull($envelope->last(ErrorDetailsStamp::class)?->getFlattenException(), 'no FlattenException travels');
    }

    /**
     * @return array<string, array{0: callable(array): array, 1: string}>
     */
    public static function provideTamperedRows(): array
    {
        $setBody = static fn (array $mutate): callable => static function (array $row) use ($mutate): array {
            $body = json_decode($row['body'], true);
            $row['body'] = json_encode(array_replace($body, $mutate));
            return $row;
        };
        return [
            'body changed' => [$setBody(['driveTransferId' => 2]), DriveQueueRowRefusedException::REASON_DECODE_REFUSED],
            'type changed' => [static function (array $row): array {
                $row['headers']['type'] = DriveOfficeRenditionMessage::class;
                return $row;
            }, DriveQueueRowRefusedException::REASON_DECODE_REFUSED],
            'signature removed' => [static function (array $row): array {
                unset($row['headers'][DriveQueueSerializer::SIGNATURE_HEADER]);
                return $row;
            }, DriveQueueRowRefusedException::REASON_DECODE_REFUSED],
            'stamp header added' => [static function (array $row): array {
                $row['headers'][DriveQueueJsonCodec::STAMP_HEADER_PREFIX . DelayStamp::class] = '{"delay":0}';
                return $row;
            }, DriveQueueRowRefusedException::REASON_DECODE_REFUSED],
            'oversized' => [static function (array $row): array {
                $row['body'] = str_repeat('x', 70000);
                return $row;
            }, DriveQueueRowRefusedException::REASON_OVERSIZED],
            'legacy PHP serialization' => [static function (array $row): array {
                return (new PhpSerializer())->encode(new Envelope(new DriveSpaceTransferMessage(1)));
            }, DriveQueueRowRefusedException::REASON_LEGACY_FORMAT],
        ];
    }

    /**
     * @param callable(array): array $tamper
     */
    #[DataProvider('provideTamperedRows')]
    public function testATamperedRowIsRefused(callable $tamper, string $expectedReasonCode): void
    {
        $driveQueueSerializer = new DriveQueueSerializer();
        $row = $tamper($driveQueueSerializer->encode(new Envelope(new DriveSpaceTransferMessage(1))));
        try {
            $driveQueueSerializer->decode($row);
            $this->fail('the row was decoded');
        } catch (DriveQueueRowRefusedException $driveQueueRowRefusedException) {
            $this->assertSame($expectedReasonCode, $driveQueueRowRefusedException->reasonCode);
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function provideBodiesOutsideTheSchema(): array
    {
        $valid = ['accountId' => null, 'tempDirFileName' => null, 'dispatchedFromWorkspaceDir' => null, 'dispatchedFromEnvironment' => null,
            'dispatchOrigin' => null, 'principalKey' => null, 'onBehalfOfPrincipalKey' => null, 'audience' => 'internal', 'driveTransferId' => 1];
        $withoutAudience = $valid;
        unset($withoutAudience['audience']);
        return [
            'unknown field' => [$valid + ['isAdmin' => true]],
            'missing field' => [$withoutAudience],
            'wrong type' => [array_replace($valid, ['driveTransferId' => '1'])],
            'nested object where a scalar belongs' => [array_replace($valid, ['principalKey' => ['class' => 'X']])],
            'unknown field in the dispatch origin' => [array_replace($valid, ['dispatchOrigin' => ['dispatchedAt' => null, 'route' => null, 'command' => null, 'class' => 'X']])],
            'too long' => [array_replace($valid, ['principalKey' => str_repeat('a', 300)])],
        ];
    }

    /**
     * A body outside its schema is refused even under a valid MAC (the codec, not only the MAC, holds the shape).
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('provideBodiesOutsideTheSchema')]
    public function testABodyOutsideTheSchemaIsRefusedByTheCodec(array $body): void
    {
        $this->expectException(DriveQueueRowRefusedException::class);
        (new DriveQueueJsonCodec())->decode(['body' => json_encode($body), 'headers' => ['type' => DriveSpaceTransferMessage::class]]);
    }

    public function testAClassOutsideTheListIsNeverBuilt(): void
    {
        $this->assertNull((new DriveQueueJsonCodec())->getMessageType(['headers' => ['type' => \stdClass::class]]));
        $this->expectException(DriveQueueRowRefusedException::class);
        (new DriveQueueJsonCodec())->decode(['body' => '{}', 'headers' => ['type' => 'DDD\\Domain\\CloudDrive\\MessageHandlers\\DriveSpaceTransferMessageSubclass']]);
    }

    public function testAnOldKeyVerifiesAndTheFirstKeySigns(): void
    {
        $oldSecret = base64_encode(random_bytes(32));
        $newSecret = base64_encode(random_bytes(32));
        $this->setSecrets($oldSecret);
        $driveQueueSerializer = new DriveQueueSerializer();
        $oldRow = $driveQueueSerializer->encode(new Envelope(new DriveSpaceTransferMessage(3)));
        $oldKeyId = $driveQueueSerializer->getCurrentKeyId();
        $this->setSecrets($newSecret . ',' . $oldSecret);
        $this->assertSame($oldKeyId, $driveQueueSerializer->decode($oldRow)->last(DriveMessageIdentityStamp::class)?->keyId, 'the old key still verifies');
        $this->assertNotSame($oldKeyId, $driveQueueSerializer->getCurrentKeyId());
        $this->setSecrets($newSecret);
        $this->expectException(DriveQueueRowRefusedException::class);
        $driveQueueSerializer->decode($oldRow);
    }

    public function testTheQueueKeyIsNotATokenKey(): void
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = \DDD\Infrastructure\Services\DDDService::instance()->getService(DriveContentTokensService::class);
        $reflectionMethod = new \ReflectionMethod($driveContentTokensService, 'getSigningKeys');
        $this->assertNotSame($reflectionMethod->invoke($driveContentTokensService, DriveContentTokensService::KIND_DELIVERY), $driveContentTokensService->getQueueSigningKeys());
    }

    /** A field's value, null while it is not initialized (the codec writes it as null) */
    protected static function readFieldValue(object $message, string $fieldName): mixed
    {
        $reflectionProperty = new \ReflectionProperty($message, $fieldName);
        return $reflectionProperty->isInitialized($message) ? $reflectionProperty->getValue($message) : null;
    }

    protected function setSecrets(string $secrets): void
    {
        $_SERVER[DriveContentTokensService::SECRET_ENV_NAME] = $_ENV[DriveContentTokensService::SECRET_ENV_NAME] = $secrets;
        putenv(DriveContentTokensService::SECRET_ENV_NAME . '=' . $secrets);
    }
}
