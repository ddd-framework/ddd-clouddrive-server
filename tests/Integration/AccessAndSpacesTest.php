<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;

/** docs/api.md 1.2-1.4, 4.2 and the routes A1, B1-B4, K1-K5 */
class AccessAndSpacesTest extends ServerApiTestCase
{
    public function testMissingAndUnknownCredentialAnswer401(): void
    {
        $response = $this->callApi('GET', '/api/drive/spaces/list', null, static::systemClaims(), credential: '');
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('CREDENTIAL_MISSING', static::json($response)['reasonCode'] ?? null);
        $response = $this->callApi('GET', '/api/drive/spaces/list', null, static::systemClaims(), credential: 'an-unknown-credential-value');
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('CREDENTIAL_UNKNOWN', static::json($response)['reasonCode'] ?? null);
    }

    public function testContextIsRequiredAndBoundToTheCall(): void
    {
        $response = $this->callApi('GET', '/api/drive/spaces/list');
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('CONTEXT_MISSING', static::json($response)['reasonCode'] ?? null);
        $contextOfAnotherCall = static::signContext('GET', '/api/drive/settings', static::systemClaims());
        $response = $this->callApi('GET', '/api/drive/spaces/list', headers: ['X-Drive-Context' => $contextOfAnotherCall]);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('CONTEXT_BINDING_MISMATCH', static::json($response)['reasonCode'] ?? null);
    }

    public function testContextSignatureAlgorithmIssuerAndLifetimeAreChecked(): void
    {
        $context = static::signContext('GET', '/api/drive/spaces/list', static::systemClaims());
        $parts = explode('.', $context);
        $forged = $parts[0] . '.' . static::encodeBase64Url((string)json_encode(['mode' => 'SYSTEM'])) . '.' . $parts[2];
        $this->assertSame('CONTEXT_INVALID', static::json($this->callApi('GET', '/api/drive/spaces/list', headers: ['X-Drive-Context' => $forged]))['reasonCode'] ?? null);
        $hs256 = static::signContext('GET', '/api/drive/spaces/list', static::systemClaims(), ['alg' => 'HS256']);
        $this->assertSame('CONTEXT_INVALID', static::json($this->callApi('GET', '/api/drive/spaces/list', headers: ['X-Drive-Context' => $hs256]))['reasonCode'] ?? null);
        $otherIssuer = static::signContext('GET', '/api/drive/spaces/list', ['iss' => 'another-host'] + static::systemClaims());
        $this->assertSame('CONTEXT_ISSUER_MISMATCH', static::json($this->callApi('GET', '/api/drive/spaces/list', headers: ['X-Drive-Context' => $otherIssuer]))['reasonCode'] ?? null);
        $tooLong = static::signContext('GET', '/api/drive/spaces/list', static::systemClaims(), lifetimeSeconds: 120);
        $this->assertSame('CONTEXT_INVALID', static::json($this->callApi('GET', '/api/drive/spaces/list', headers: ['X-Drive-Context' => $tooLong]))['reasonCode'] ?? null);
        $expired = static::signContext('GET', '/api/drive/spaces/list', static::systemClaims(), issuedAt: time() - 120);
        $this->assertSame('CONTEXT_EXPIRED', static::json($this->callApi('GET', '/api/drive/spaces/list', headers: ['X-Drive-Context' => $expired]))['reasonCode'] ?? null);
    }

    public function testRegisteredContextIsUsedById(): void
    {
        $context = static::signContext('GET', '/api/drive/spaces/list', static::systemClaims());
        $response = $this->callApi('POST', '/api/drive/contexts', ['context' => $context]);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $contextId = static::json($response)['contextId'];
        $again = static::json($this->callApi('POST', '/api/drive/contexts', ['context' => $context]))['contextId'];
        $this->assertSame($contextId, $again, 'the same JWS answers the same id');
        $this->assertSame(200, $this->callApi('GET', '/api/drive/spaces/list', headers: ['X-Drive-Context-Id' => $contextId])->getStatusCode());
        $this->assertSame(401, $this->callApi('GET', '/api/drive/settings', headers: ['X-Drive-Context-Id' => $contextId])->getStatusCode(), 'cb binds the registered context to its call');
        $this->assertSame('CONTEXT_ID_UNKNOWN', static::json($this->callApi('GET', '/api/drive/spaces/list', headers: ['X-Drive-Context-Id' => 'ctx_' . str_repeat('0', 32)]))['reasonCode'] ?? null);
    }

    public function testSystemRoutesRefuseUserContexts(): void
    {
        $response = $this->callApi('PUT', '/api/drive/system/spaces/keys/library', ['spaceKind' => 'library'], static::userClaims(unrestrictedRights: ['READ', 'WRITE', 'MANAGE']), 'k1-user');
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('SYSTEM_ONLY', static::json($response)['reasonCode'] ?? null);
        $this->assertSame('SYSTEM_ONLY', static::json($this->callApi('GET', '/api/drive/changes', null, static::userClaims()))['reasonCode'] ?? null);
    }

    public function testReadOnlyCredentialRefusesMutatingRoutes(): void
    {
        $response = $this->callApi('PUT', '/api/drive/system/spaces/keys/library', ['spaceKind' => 'library'], static::systemClaims(), 'k1-ro', credential: ServerTestEnvironment::READ_ONLY_CREDENTIAL);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('READ_ONLY_CREDENTIAL', static::json($response)['reasonCode'] ?? null);
        $this->assertSame(200, $this->callApi('GET', '/api/drive/spaces/list', null, static::systemClaims(), credential: ServerTestEnvironment::READ_ONLY_CREDENTIAL)->getStatusCode());
    }

    public function testEnsureSpaceIsIdempotentByKeyAndOperationKeysReplay(): void
    {
        $space = $this->createSpace('library', ['library']);
        $this->assertSame('library', $space['spaceKey']);
        $this->assertSame(['library'], $space['scopeKeys'], 'a SYSTEM answer carries the scope keys');
        $response = $this->callApi('PUT', '/api/drive/system/spaces/keys/library', ['spaceKind' => 'default', 'scopeKeys' => ['library']], static::systemClaims(), 'create-library-second');
        $this->assertSame($space['id'], static::json($response)['driveSpace']['id'], 'K1 finds the space of its key');
        $replay = $this->callApi('PUT', '/api/drive/system/spaces/keys/library', ['spaceKind' => 'default', 'audience' => 'INTERNAL', 'title' => 'Space library', 'scopeKeys' => ['library']], static::systemClaims(), 'create-library');
        $this->assertSame(200, $replay->getStatusCode());
        $this->assertSame('true', $replay->headers->get('X-Drive-Operation-Replayed'));
        $mismatch = $this->callApi('PUT', '/api/drive/system/spaces/keys/library', ['spaceKind' => 'other'], static::systemClaims(), 'create-library');
        $this->assertSame(409, $mismatch->getStatusCode());
        $this->assertSame('OPERATION_KEY_MISMATCH', static::json($mismatch)['reasonCode'] ?? null);
        $missingKey = $this->callApi('POST', '/api/drive/system/spaces/' . $space['id'] . '/limits', ['title' => 'x'], static::systemClaims());
        $this->assertSame('OPERATION_KEY_REQUIRED', static::json($missingKey)['reasonCode'] ?? null);
        $invalidKey = $this->callApi('POST', '/api/drive/system/spaces/' . $space['id'] . '/limits', ['title' => 'x'], static::systemClaims(), 'a key with spaces');
        $this->assertSame('OPERATION_KEY_INVALID', static::json($invalidKey)['reasonCode'] ?? null);
    }

    public function testScopeGrantsDecideWhatAUserReads(): void
    {
        $ownDrive = $this->createSpace('agentSpace:7', ['agentDrive:account:7']);
        $worldDrive = $this->createSpace('world:3', ['worldFiles:3']);
        $listOf = fn(array $claims): array => array_map(
            static fn(array $space): int => (int)$space['id'],
            static::json($this->callApi('GET', '/api/drive/spaces/list', null, $claims))['driveSpaces']['elements'] ?? []
        );
        $this->assertSame([], $listOf(static::userClaims('account:9')), 'no grant, no space');
        $this->assertSame([(int)$ownDrive['id']], $listOf(static::userClaims('account:7', [['scopeKeys' => ['agentDrive:account:7'], 'rights' => ['READ', 'WRITE']]])));
        $this->assertSame([(int)$worldDrive['id']], $listOf(static::userClaims('account:5', [['scopeKeys' => ['worldFiles:*'], 'rights' => ['READ']]])), 'a key ending in :* matches by prefix');
        $all = $listOf(static::userClaims('account:1', [], ['READ']));
        sort($all);
        $this->assertSame([(int)$ownDrive['id'], (int)$worldDrive['id']], $all, 'unrestricted READ reads every space');
        $this->assertSame(404, $this->callApi('GET', '/api/drive/spaces/' . $worldDrive['id'], null, static::userClaims('account:9'))->getStatusCode());
        $userAnswer = static::json($this->callApi('GET', '/api/drive/spaces/' . $ownDrive['id'], null, static::userClaims('account:7', [['scopeKeys' => ['agentDrive:account:7'], 'rights' => ['READ']]])));
        $this->assertArrayNotHasKey('scopeKeys', $userAnswer['driveSpace'], 'a USER answer never carries scope keys');
        $settings = $this->callApi('POST', '/api/drive/spaces/' . $ownDrive['id'] . '/settings', ['quotaBytes' => 1000], static::userClaims('account:7', [['scopeKeys' => ['agentDrive:account:7'], 'rights' => ['READ', 'WRITE']]]), 'settings-no-manage');
        $this->assertSame(403, $settings->getStatusCode(), 'B3 needs MANAGE');
        $settings = $this->callApi('POST', '/api/drive/spaces/' . $ownDrive['id'] . '/settings', ['quotaBytes' => 1000], static::userClaims('account:7', [['scopeKeys' => ['agentDrive:account:7'], 'rights' => ['MANAGE']]]), 'settings-manage');
        $this->assertSame(200, $settings->getStatusCode(), (string)$settings->getContent());
        $this->assertSame(1000, static::json($settings)['driveSpace']['quotaBytes']);
    }

    public function testScopeKeysLimitsAndQueries(): void
    {
        $space = $this->createSpace('world:4', ['worldFiles:4']);
        $response = $this->callApi('PUT', '/api/drive/system/spaces/' . $space['id'] . '/scopeKeys', ['scopeKeys' => ['worldFiles:44', 'campaign:1']], static::systemClaims(), 'scope-keys');
        $this->assertSame(['campaign:1', 'worldFiles:44'], static::json($response)['driveSpace']['scopeKeys']);
        $response = $this->callApi('POST', '/api/drive/system/spaces/' . $space['id'] . '/limits', ['title' => 'Renamed', 'maxFileSizeBytes' => 2048], static::systemClaims(), 'limits');
        $this->assertSame('Renamed', static::json($response)['driveSpace']['title']);
        $this->assertSame(404, $this->callApi('GET', '/api/drive/system/spaces/keys/unknown', null, static::systemClaims())->getStatusCode());
        $this->assertSame((int)$space['id'], static::json($this->callApi('GET', '/api/drive/system/spaces/keys/world%3A4', null, static::systemClaims()))['driveSpace']['id']);
        $byKey = static::json($this->callApi('POST', '/api/drive/system/spaces/query', ['spaceKeys' => ['world:4']], static::systemClaims()));
        $this->assertCount(1, $byKey['driveSpaces']['elements']);
        $byScopeKey = static::json($this->callApi('POST', '/api/drive/system/spaces/query', ['scopeKeys' => ['campaign:1', 'unknown:9']], static::systemClaims()));
        $this->assertSame([(int)$space['id']], array_column($byScopeKey['driveSpaces']['elements'], 'id'), 'a space is found by one of its scope keys');
        $this->assertSame([], static::json($this->callApi('POST', '/api/drive/system/spaces/query', ['scopeKeys' => ['worldFiles:4']], static::systemClaims()))['driveSpaces']['elements'] ?? [], 'a replaced scope key finds nothing');
        $userQuery = static::json($this->callApi('POST', '/api/drive/spaces/query', ['driveSpaceIds' => [(int)$space['id']]], static::userClaims('account:2')));
        $this->assertCount(0, $userQuery['driveSpaces']['elements'] ?? [], 'B4 leaves out what the caller cannot read');
        $this->assertSame(400, $this->callApi('POST', '/api/drive/spaces/query', ['scopeKeys' => ['campaign:1']], static::userClaims('account:2'))->getStatusCode(), 'scopeKeys is SYSTEM only');
        $this->assertCount(1, static::json($this->callApi('POST', '/api/drive/system/spaces/query', ['scopeKeys' => [' campaign:1 ']], static::systemClaims()))['driveSpaces']['elements'], 'keys are trimmed');
    }

    public function testProbesNeedNoCredential(): void
    {
        foreach (['/healthz', '/readyz'] as $probePath) {
            $probe = $this->callApi('GET', $probePath, credential: '');
            $this->assertSame(200, $probe->getStatusCode());
            $this->assertSame('application/json', $probe->headers->get('Content-Type'), 'a file served by the web server never passes');
            $this->assertSame(['status' => 'ok', 'service' => 'clouddrive-server'], static::json($probe));
        }
    }
}
