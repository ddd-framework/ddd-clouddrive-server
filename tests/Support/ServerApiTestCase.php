<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveCallBinding;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Calls the service's routes through the reference kernel on the throwaway PostgreSQL: a signed call context per call
 * (Ed25519 key of the test environment, `cb` of the call), the test credentials, operation keys. Skipped without
 * DDD_CLOUDDRIVE_SERVER_TEST_DB=1.
 */
abstract class ServerApiTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!ServerTestEnvironment::hasDatabase()) {
            $this->markTestSkipped('Needs the test PostgreSQL (DDD_CLOUDDRIVE_SERVER_TEST_DB=1, tests/Integration/docker-compose.yml).');
        }
        ServerTestDatabaseSchema::createOnce();
        ServerTestDatabaseSchema::emptyAllTables();
        DriveCallContextService::instance()->reset();
        DDDService::instance()->deactivateCaches();
        // a test that left a fetched job unacknowledged leaves no job in hand for the next one (lease fencing)
        /** @var DriveQueueConsumerService $driveQueueConsumerService */
        $driveQueueConsumerService = DDDService::instance()->getService(DriveQueueConsumerService::class);
        $driveQueueConsumerService->setCurrentLeaseId(null);
    }

    /**
     * @param array<string, mixed> $claims the payload beside iss, aud, iat, exp, jti, cb
     * @param array<string, mixed> $headerOverrides
     */
    public static function signContext(string $method, string $path, array $claims, array $headerOverrides = [], ?int $issuedAt = null, ?int $lifetimeSeconds = 30): string
    {
        $issuedAt ??= time();
        $header = array_replace(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => ServerTestEnvironment::KEY_ID], $headerOverrides);
        $payload = array_replace([
            'iss' => ServerTestEnvironment::HOST_ID,
            'aud' => 'clouddrive-service',
            'iat' => $issuedAt,
            'exp' => $issuedAt + (int)$lifetimeSeconds,
            'jti' => bin2hex(random_bytes(16)),
            'cb' => DriveCallBinding::hashOfCall($method, $path),
        ], $claims);
        $signingInput = static::encodeBase64Url((string)json_encode($header)) . '.' . static::encodeBase64Url((string)json_encode($payload));
        return $signingInput . '.' . static::encodeBase64Url(sodium_crypto_sign_detached($signingInput, ServerTestEnvironment::getSigningSecretKey()));
    }

    /** @return array<string, mixed> the claims of a SYSTEM caller */
    public static function systemClaims(string $job = 'test'): array
    {
        return ['mode' => DriveCallClaims::MODE_SYSTEM, 'principalKey' => 'system:' . $job, 'audience' => DriveCallClaims::AUDIENCE_INTERNAL];
    }

    /**
     * @param array<int, array{scopeKeys: string[], rights: string[]}> $scopeGrants
     * @param string[] $unrestrictedRights
     * @return array<string, mixed> the claims of a person
     */
    public static function userClaims(string $principalKey = 'account:1', array $scopeGrants = [], array $unrestrictedRights = [], string $audience = DriveCallClaims::AUDIENCE_INTERNAL, ?string $onBehalfOfPrincipalKey = null): array
    {
        $claims = [
            'mode' => DriveCallClaims::MODE_USER,
            'principalKey' => $principalKey,
            'audience' => $audience,
            'unrestrictedRights' => $unrestrictedRights,
            'scopeGrants' => $scopeGrants,
        ];
        if ($onBehalfOfPrincipalKey !== null) {
            $claims['onBehalfOfPrincipalKey'] = $onBehalfOfPrincipalKey;
        }
        return $claims;
    }

    /**
     * One call of the JSON API with a fresh context (`$claims` null = no context header)
     *
     * @param array<string, mixed>|string|null $body
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $claims
     */
    public function callApi(string $method, string $path, array|string|null $body = null, ?array $claims = null, ?string $operationKey = null, array $headers = [], string $credential = ServerTestEnvironment::NORMAL_CREDENTIAL): Response
    {
        $pathOnly = (string)parse_url($path, PHP_URL_PATH);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($credential !== '') {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $credential;
        }
        if ($claims !== null) {
            $server['HTTP_X_DRIVE_CONTEXT'] = static::signContext($method, $pathOnly, $claims);
        }
        if ($operationKey !== null) {
            $server['HTTP_X_DRIVE_OPERATION_KEY'] = $operationKey;
        }
        foreach ($headers as $headerName => $headerValue) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $headerName))] = $headerValue;
        }
        $content = is_array($body) ? (string)json_encode($body) : $body;
        return $this->handle(Request::create($path, $method, [], [], [], $server, $content));
    }

    public function handle(Request $request): Response
    {
        $kernel = TestKernelRegistry::get();
        // DDD_CLOUDDRIVE_SERVER_TEST_DEBUG=1: an unhandled exception surfaces as itself instead of a 500 page
        $response = getenv('DDD_CLOUDDRIVE_SERVER_TEST_DEBUG') === '1'
            ? $kernel->handle($request, \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST, false)
            : $kernel->handle($request);
        // the body is serialized lazily: read it before the request ends
        $response->getContent();
        $kernel->terminate($request, $response);
        return $response;
    }

    /** The body of any response, a streamed one included */
    public static function body(Response $response): string
    {
        $content = $response->getContent();
        if ($content !== false) {
            return $content;
        }
        ob_start();
        $response->sendContent();
        return (string)ob_get_clean();
    }

    /** @return array<string, mixed> */
    public static function json(Response $response): array
    {
        $data = json_decode((string)$response->getContent(), true);
        return is_array($data) ? $data : [];
    }

    /** @return array<int, array<string, mixed>> the elements of a serialized set */
    public static function elements(?array $set): array
    {
        return array_values((array)($set['elements'] ?? []));
    }

    public static function encodeBase64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return array<string, mixed> claims with every right on the space keys given */
    public static function writerClaims(string $principalKey, array $scopeKeys, array $rights = ['MANAGE']): array
    {
        return static::userClaims($principalKey, [['scopeKeys' => $scopeKeys, 'rights' => $rights]]);
    }

    /**
     * One call of a byte route (no credential, no context)
     *
     * @param array<string, string> $headers
     */
    public function callBytes(string $method, string $path, ?string $body = null, array $headers = [], string $credential = ServerTestEnvironment::NORMAL_CREDENTIAL): Response
    {
        // the byte routes are internal: the host's credential travels with every call
        $server = $credential !== '' ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $credential] : [];
        foreach ($headers as $headerName => $headerValue) {
            $server[in_array(strtolower($headerName), ['content-type', 'content-length'], true) ? strtoupper(str_replace('-', '_', $headerName)) : 'HTTP_' . strtoupper(str_replace('-', '_', $headerName))] = $headerValue;
        }
        if ($body !== null && !isset($server['CONTENT_LENGTH'])) {
            $server['CONTENT_LENGTH'] = (string)strlen($body);
        }
        return $this->handle(Request::create($path, $method, [], [], [], $server, $body));
    }

    /**
     * A file uploaded through F1, F3 and F5 (synchronous ingest, scanner `none`): the node answer as JSON
     *
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $completeFields
     * @return array<string, mixed>
     */
    public function uploadFile(int $driveSpaceId, string $name, string $content, array $claims, array $completeFields = [], string $keyPrefix = 'up'): array
    {
        $reservation = $this->callApi('POST', '/api/drive/spaces/' . $driveSpaceId . '/uploads', [
            'sizeBytes' => strlen($content),
            'contentType' => 'text/plain',
            'fileName' => $name,
        ], $claims, $keyPrefix . '-reserve-' . $name);
        $this->assertSame(200, $reservation->getStatusCode(), (string)$reservation->getContent());
        $reservationData = static::json($reservation)['reservation'];
        $driveBlobId = (int)$reservationData['driveBlobId'];
        if (!($reservationData['isContentKnown'] ?? false)) {
            $this->assertSame('/drive-content/uploads/content', $reservationData['uploadUrl'] ?? null);
            $put = $this->callBytes('PUT', '/drive-content/uploads/content', $content, ['X-Drive-Token' => (string)$reservationData['uploadToken'], 'Content-Type' => 'application/octet-stream']);
            $this->assertSame(200, $put->getStatusCode(), (string)$put->getContent());
        }
        $complete = $this->callApi('POST', '/api/drive/uploads/' . $driveBlobId . '/complete', ['name' => $name] + $completeFields, $claims, $keyPrefix . '-complete-' . $name);
        $this->assertSame(200, $complete->getStatusCode(), (string)$complete->getContent());
        return static::json($complete);
    }

    /** A space created through K1 (SYSTEM), answered as JSON */
    public function createSpace(string $spaceKey, array $scopeKeys = [], string $spaceKind = 'default', string $audience = 'INTERNAL'): array
    {
        $response = $this->callApi('PUT', '/api/drive/system/spaces/keys/' . rawurlencode($spaceKey), [
            'spaceKind' => $spaceKind,
            'audience' => $audience,
            'title' => 'Space ' . $spaceKey,
            'scopeKeys' => $scopeKeys,
        ], static::systemClaims(), 'create-' . $spaceKey);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        return static::json($response)['driveSpace'];
    }
}
