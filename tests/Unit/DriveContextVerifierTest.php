<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceUnauthorizedException;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveCallBinding;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveContextVerifier;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use PHPUnit\Framework\TestCase;

/** docs/api.md 1.3: the call context as EdDSA JWS bound to its call */
class DriveContextVerifierTest extends TestCase
{
    public function testValidContextGivesItsClaims(): void
    {
        $claims = DriveContextVerifier::verify(
            ServerApiTestCase::signContext('GET', '/api/drive/spaces/list', ServerApiTestCase::userClaims('account:7', [['scopeKeys' => ['a:1'], 'rights' => ['READ']]], ['READ'], 'SHARED', 'account:1')),
            ServerTestEnvironment::HOST_ID,
            DriveCallClaims::CREDENTIAL_NORMAL,
            DriveCallBinding::hashOfCall('GET', '/api/drive/spaces/list')
        );
        $this->assertSame('USER', $claims->mode);
        $this->assertSame('account:7', $claims->principalKey);
        $this->assertSame('account:1', $claims->onBehalfOfPrincipalKey);
        $this->assertSame('SHARED', $claims->audience);
        $this->assertSame(['READ'], $claims->unrestrictedRights);
        $this->assertSame(1, $claims->scopeGrants->count());
        $this->assertSame(ServerTestEnvironment::HOST_ID, $claims->hostId);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedContexts(): array
    {
        $valid = static fn(array $claims = [], array $header = [], ?int $issuedAt = null, int $lifetime = 30): string => ServerApiTestCase::signContext('GET', '/x', $claims + ServerApiTestCase::systemClaims(), $header, $issuedAt, $lifetime);
        return [
            'not a JWS' => ['abc', 'CONTEXT_INVALID'],
            'alg none' => [(function () use ($valid) {
                $parts = explode('.', $valid());
                return ServerApiTestCase::encodeBase64Url('{"alg":"none","kid":"' . ServerTestEnvironment::KEY_ID . '"}') . '.' . $parts[1] . '.' . $parts[2];
            })(), 'CONTEXT_INVALID'],
            'unknown key' => [$valid([], ['kid' => 'other-key']), 'CONTEXT_INVALID'],
            'other audience' => [$valid(['aud' => 'another-service']), 'CONTEXT_INVALID'],
            'other issuer' => [$valid(['iss' => 'another-host']), 'CONTEXT_ISSUER_MISMATCH'],
            'lives too long' => [$valid([], [], null, 61), 'CONTEXT_INVALID'],
            'expired' => [$valid([], [], time() - 100), 'CONTEXT_EXPIRED'],
            'issued in the future' => [$valid([], [], time() + 60), 'CONTEXT_EXPIRED'],
            'other call' => [ServerApiTestCase::signContext('GET', '/y', ServerApiTestCase::systemClaims()), 'CONTEXT_BINDING_MISMATCH'],
            'no mode' => [$valid(['mode' => 'ADMIN']), 'CONTEXT_INVALID'],
            'bad audience' => [$valid(['audience' => 'PUBLIC']), 'CONTEXT_INVALID'],
            'bad right' => [$valid(['mode' => 'USER', 'unrestrictedRights' => ['OWN']]), 'CONTEXT_INVALID'],
            'canEmptyTrash not a bool' => [$valid(['mode' => 'USER', 'scopeGrants' => [['scopeKeys' => ['a'], 'rights' => ['WRITE'], 'canEmptyTrash' => 'yes']]]), 'CONTEXT_INVALID'],
            'EMPTY_TRASH named as a right' => [$valid(['mode' => 'USER', 'scopeGrants' => [['scopeKeys' => ['a'], 'rights' => ['EMPTY_TRASH']]]]), 'CONTEXT_INVALID'],
            'too many grants' => [$valid(['mode' => 'USER', 'scopeGrants' => array_fill(0, 201, ['scopeKeys' => ['a'], 'rights' => ['READ']])]), 'CONTEXT_INVALID'],
        ];
    }

    public function testTheEmptyTrashFlagOfAGrantTravelsAndIsOptional(): void
    {
        $grants = [['scopeKeys' => ['a:1'], 'rights' => ['READ', 'WRITE'], 'canEmptyTrash' => true], ['scopeKeys' => ['a:2'], 'rights' => ['READ', 'WRITE']]];
        $claims = DriveContextVerifier::verify(
            ServerApiTestCase::signContext('GET', '/x', ServerApiTestCase::userClaims('account:7', $grants)),
            ServerTestEnvironment::HOST_ID,
            DriveCallClaims::CREDENTIAL_NORMAL,
            DriveCallBinding::hashOfCall('GET', '/x')
        );
        [$emptyingGrant, $writingGrant] = $claims->scopeGrants->getElements();
        $this->assertTrue($emptyingGrant->canEmptyTrash);
        $this->assertFalse($writingGrant->canEmptyTrash, 'a client before the grant sends no key');
        $this->assertTrue($claims->hasRightOnScopeKeys(['a:1'], DriveCallClaims::RIGHT_EMPTY_TRASH));
        $this->assertFalse($claims->hasRightOnScopeKeys(['a:2'], DriveCallClaims::RIGHT_EMPTY_TRASH));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedContexts')]
    public function testRefusedContexts(string $jws, string $reasonCode): void
    {
        try {
            DriveContextVerifier::verify($jws, ServerTestEnvironment::HOST_ID, DriveCallClaims::CREDENTIAL_NORMAL, DriveCallBinding::hashOfCall('GET', '/x'));
            $this->fail('accepted');
        } catch (DriveServiceUnauthorizedException $exception) {
            $this->assertSame($reasonCode, $exception->reasonCode);
        }
    }

    public function testSignatureOverAlteredPayloadIsRefused(): void
    {
        $parts = explode('.', ServerApiTestCase::signContext('GET', '/x', ServerApiTestCase::userClaims('account:1')));
        $payload = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true);
        $payload['unrestrictedRights'] = ['MANAGE'];
        $forged = $parts[0] . '.' . ServerApiTestCase::encodeBase64Url((string)json_encode($payload)) . '.' . $parts[2];
        $this->expectException(DriveServiceUnauthorizedException::class);
        DriveContextVerifier::verify($forged, ServerTestEnvironment::HOST_ID, DriveCallClaims::CREDENTIAL_NORMAL, DriveCallBinding::hashOfCall('GET', '/x'));
    }
}
