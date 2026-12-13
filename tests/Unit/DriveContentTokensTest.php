<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveDeliveryToken;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveUploadToken;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveWorkingCopyToken;
use DDD\Domain\CloudDrive\Services\Server\DriveContentTokensService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use PHPUnit\Framework\TestCase;

/** docs/api.md 1.5: delivery, upload and working-copy tokens (HMAC per kind, no fallback to APP_SECRET) */
class DriveContentTokensTest extends TestCase
{
    protected DriveContentTokensService $driveContentTokensService;

    protected function setUp(): void
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        $this->driveContentTokensService = $driveContentTokensService;
    }

    public function testDeliveryTokenRoundTripAndExpiry(): void
    {
        $token = $this->driveContentTokensService->createDeliveryToken(static::deliveryToken(time() + 60));
        $read = $this->driveContentTokensService->readDeliveryToken($token);
        $this->assertNotNull($read);
        $this->assertSame(5, $read->driveNodeId);
        $this->assertSame('account:9', $read->principalKey);
        $this->assertFalse($read->isExpired());
        $expired = $this->driveContentTokensService->readDeliveryToken($this->driveContentTokensService->createDeliveryToken(static::deliveryToken(time() - 1)));
        $this->assertNotNull($expired, 'a genuine expired token is read (and refused by E4 with TOKEN_EXPIRED)');
        $this->assertTrue($expired->isExpired());
        $this->assertStringStartsWith('/drive-content/deliveries?token=', $this->driveContentTokensService->buildDeliveryUrl($token));
        $this->assertFalse($read->isPreviewLane, 'a token without the lane claim (also one issued before it) is no preview token');
    }

    public function testAPreviewTokenCarriesItsLaneAndGetsTheLanePath(): void
    {
        $driveDeliveryToken = static::deliveryToken(time() + 60);
        $driveDeliveryToken->isPreviewLane = true;
        $token = $this->driveContentTokensService->createDeliveryToken($driveDeliveryToken);
        $this->assertTrue($this->driveContentTokensService->readDeliveryToken($token)?->isPreviewLane);
        $this->assertStringStartsWith('/drive-content/deliveries/preview?token=', $this->driveContentTokensService->buildDeliveryUrl($token, true));
    }

    public function testAlteredOrForeignTokensAreRefused(): void
    {
        $token = $this->driveContentTokensService->createDeliveryToken(static::deliveryToken(time() + 60));
        [$payload, $mac] = explode('.', $token);
        $this->assertNull($this->driveContentTokensService->readDeliveryToken($payload . '.' . strrev($mac)));
        $this->assertNull($this->driveContentTokensService->readDeliveryToken(strrev($payload) . '.' . $mac));
        $this->assertNull($this->driveContentTokensService->readDeliveryToken('garbage'));
        $uploadToken = $this->driveContentTokensService->createUploadToken(static::uploadToken(time() + 60));
        $this->assertNull($this->driveContentTokensService->readDeliveryToken($uploadToken), 'a token of another kind is no delivery token');
        $this->assertNull($this->driveContentTokensService->readWorkingCopyToken($uploadToken));
    }

    public function testUploadAndWorkingCopyTokens(): void
    {
        $read = $this->driveContentTokensService->readUploadToken($this->driveContentTokensService->createUploadToken(static::uploadToken(time() + 60)));
        $this->assertSame(11, $read?->driveBlobId);
        $this->assertNull($this->driveContentTokensService->readUploadToken($this->driveContentTokensService->createUploadToken(static::uploadToken(time() - 1))), 'an expired upload token is refused');
        $driveWorkingCopyToken = new DriveWorkingCopyToken();
        $driveWorkingCopyToken->driveWorkingCopyId = 3;
        $driveWorkingCopyToken->driveSpaceId = 2;
        $driveWorkingCopyToken->principalKey = 'account:9';
        $driveWorkingCopyToken->operations = [DriveWorkingCopyToken::OPERATION_READ_RESTORE];
        $driveWorkingCopyToken->expiresAt = time() + 60;
        $read = $this->driveContentTokensService->readWorkingCopyToken($this->driveContentTokensService->createWorkingCopyToken($driveWorkingCopyToken));
        $this->assertTrue($read?->allows(DriveWorkingCopyToken::OPERATION_READ_RESTORE));
        $this->assertFalse($read?->allows(DriveWorkingCopyToken::OPERATION_PUT_STAGED));
    }

    public function testTooLongFileNameIsRefused(): void
    {
        $driveDeliveryToken = static::deliveryToken(time() + 60);
        $driveDeliveryToken->fileName = str_repeat('a', 300) . '.txt';
        $this->expectException(DriveServiceBadRequestException::class);
        $this->driveContentTokensService->createDeliveryToken($driveDeliveryToken);
    }

    protected static function deliveryToken(int $expiresAt): DriveDeliveryToken
    {
        $driveDeliveryToken = new DriveDeliveryToken();
        $driveDeliveryToken->driveNodeId = 5;
        $driveDeliveryToken->driveFileVersionId = 6;
        $driveDeliveryToken->purpose = 'DOWNLOAD';
        $driveDeliveryToken->principalKey = 'account:9';
        $driveDeliveryToken->audience = 'INTERNAL';
        $driveDeliveryToken->expiresAt = $expiresAt;
        return $driveDeliveryToken;
    }

    protected static function uploadToken(int $expiresAt): DriveUploadToken
    {
        $driveUploadToken = new DriveUploadToken();
        $driveUploadToken->driveBlobId = 11;
        $driveUploadToken->driveSpaceId = 2;
        $driveUploadToken->principalKey = 'account:9';
        $driveUploadToken->sizeBytes = 10;
        $driveUploadToken->partCount = 0;
        $driveUploadToken->expiresAt = $expiresAt;
        return $driveUploadToken;
    }
}
