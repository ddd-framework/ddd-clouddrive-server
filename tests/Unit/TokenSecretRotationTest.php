<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveUploadToken;
use DDD\Domain\CloudDrive\Services\Server\DriveContentTokensService;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;

/**
 * Rotation of `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` (docs/operations.md): a comma list; the first secret signs, every one
 * verifies. A rotation puts the new secret first and keeps the old one behind it for the longest token lifetime.
 */
class TokenSecretRotationTest extends TestCase
{
    protected ?string $previousSecret = null;

    protected function setUp(): void
    {
        $this->previousSecret = $_ENV[DriveContentTokensService::SECRET_ENV_NAME] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->previousSecret === null) {
            unset($_ENV[DriveContentTokensService::SECRET_ENV_NAME]);
            return;
        }
        $_ENV[DriveContentTokensService::SECRET_ENV_NAME] = $this->previousSecret;
    }

    public function testTheFirstSecretSignsAndEverySecretVerifies(): void
    {
        $oldSecret = base64_encode(random_bytes(32));
        $newSecret = base64_encode(random_bytes(32));
        $_ENV[DriveContentTokensService::SECRET_ENV_NAME] = $oldSecret;
        $oldToken = $this->getService()->createUploadToken(static::uploadToken());

        $_ENV[DriveContentTokensService::SECRET_ENV_NAME] = $newSecret . ',' . $oldSecret;
        $this->assertSame(11, $this->getService()->readUploadToken($oldToken)?->driveBlobId, 'a token of the old secret still holds');
        $newToken = $this->getService()->createUploadToken(static::uploadToken());
        $this->assertNotSame($oldToken, $newToken, 'the new secret signs');

        $_ENV[DriveContentTokensService::SECRET_ENV_NAME] = $newSecret;
        $this->assertNull($this->getService()->readUploadToken($oldToken), 'the old secret removed: its tokens end');
        $this->assertSame(11, $this->getService()->readUploadToken($newToken)?->driveBlobId);

        $_ENV[DriveContentTokensService::SECRET_ENV_NAME] = ' ' . $newSecret . ' , ' . $oldSecret . ' ,';
        $this->assertSame(11, $this->getService()->readUploadToken($oldToken)?->driveBlobId, 'blanks and an empty entry are ignored');
    }

    public function testEveryListedSecretNeedsItsLength(): void
    {
        $_ENV[DriveContentTokensService::SECRET_ENV_NAME] = base64_encode(random_bytes(32)) . ',too-short';
        $this->expectExceptionMessage('at least 32 bytes');
        $this->getService()->createUploadToken(static::uploadToken());
    }

    protected function getService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }

    protected static function uploadToken(): DriveUploadToken
    {
        $driveUploadToken = new DriveUploadToken();
        $driveUploadToken->driveBlobId = 11;
        $driveUploadToken->driveSpaceId = 2;
        $driveUploadToken->principalKey = 'account:9';
        $driveUploadToken->sizeBytes = 10;
        $driveUploadToken->partCount = 0;
        $driveUploadToken->expiresAt = time() + 60;
        return $driveUploadToken;
    }
}
