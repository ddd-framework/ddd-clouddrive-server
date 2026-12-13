<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveDeliveryToken;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentTokensService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;

/**
 * bytes always pass the host's backend. The byte routes are internal and take the host's credential
 * with the token of the purpose (docs/api.md 1.5): no credential 401, another host's credential 403, a READ_ONLY
 * credential reads but never writes, an expired delivery token 403 TOKEN_EXPIRED (no 307), ranges as the host's nginx
 * or PHP forwards them.
 */
class BytesThroughHostTest extends ServerApiTestCase
{
    public function testDeliveryNeedsTheIssuingHostsCredential(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $node = $this->uploadFile((int)$space['id'], 'range.txt', 'hello drive', $claims)['driveNode'];
        $url = (string)static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id']], $claims))['url'];

        $this->assertSame(401, $this->callBytes('GET', $url, null, [], '')->getStatusCode(), 'a valid token without the credential is 401');
        $this->assertSame(401, $this->callBytes('GET', $url, null, [], 'unknown-credential')->getStatusCode());
        $foreignHost = $this->callBytes('GET', $url, null, [], ServerTestEnvironment::OTHER_HOST_CREDENTIAL);
        $this->assertSame(403, $foreignHost->getStatusCode(), 'a token of another host');
        $this->assertSame('TOKEN_INVALID', static::json($foreignHost)['reasonCode'] ?? null);
        $this->assertSame('no-referrer', $foreignHost->headers->get('Referrer-Policy'), 'also on a refusal (x-accel drops the host\'s headers)');
        $this->assertStringContainsString('no-store', (string)$foreignHost->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $this->callBytes('GET', $url, null, [], '')->headers->get('Referrer-Policy'), 'also on 401');
        $this->assertSame('hello drive', static::body($this->callBytes('GET', $url, null, [], ServerTestEnvironment::READ_ONLY_CREDENTIAL)), 'READ_ONLY reads');

        $range = $this->callBytes('GET', $url, null, ['Range' => 'bytes=0-4']);
        $this->assertSame(206, $range->getStatusCode());
        $this->assertSame('hello', static::body($range));
        $this->assertSame('bytes 0-4/11', $range->headers->get('Content-Range'));
        $this->assertSame('no-referrer', $range->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('private', (string)$range->headers->get('Cache-Control'));
        $this->assertSame(1, count($range->headers->all('cache-control')), 'one Cache-Control line, set by the service');
        $this->assertSame(416, $this->callBytes('GET', $url, null, ['Range' => 'bytes=50-60'])->getStatusCode());
        $etag = (string)$this->callBytes('GET', $url)->headers->get('ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->callBytes('GET', $url, null, ['If-None-Match' => $etag])->getStatusCode());
        $this->assertNull($range->headers->get('Location'));
    }

    public function testExpiredDeliveryIsRefusedWithoutRedirect(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $node = $this->uploadFile((int)$space['id'], 'old.txt', 'old', $claims)['driveNode'];
        $hostClaims = DriveCallClaims::forSystem('test');
        $hostClaims->hostId = ServerTestEnvironment::HOST_ID;
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        $token = DriveCallContextService::instance()->runWithClaims($hostClaims, static function () use ($driveContentTokensService, $node): string {
            $driveDeliveryToken = new DriveDeliveryToken();
            $driveDeliveryToken->driveNodeId = (int)$node['id'];
            $driveDeliveryToken->driveFileVersionId = (int)$node['currentVersionId'];
            $driveDeliveryToken->purpose = 'DOWNLOAD';
            $driveDeliveryToken->principalKey = 'account:1';
            $driveDeliveryToken->audience = 'INTERNAL';
            $driveDeliveryToken->expiresAt = time() - 1;
            return $driveContentTokensService->createDeliveryToken($driveDeliveryToken);
        });
        $expired = $this->callBytes('GET', '/drive-content/deliveries?token=' . rawurlencode($token));
        $this->assertSame(403, $expired->getStatusCode());
        $this->assertSame('TOKEN_EXPIRED', static::json($expired)['reasonCode'] ?? null);
    }

    public function testUploadsNeedAWritingCredentialAndTheirOwnBlob(): void
    {
        $space = $this->createSpace('library', ['library']);
        $claims = static::writerClaims('account:1', ['library'], ['WRITE']);
        $reservation = static::json($this->callApi('POST', '/api/drive/spaces/' . $space['id'] . '/uploads', ['sizeBytes' => 3, 'contentType' => 'text/plain', 'fileName' => 'up.txt'], $claims, 'reserve'))['reservation'];
        $headers = ['X-Drive-Token' => (string)$reservation['uploadToken']];
        $this->assertSame(401, $this->callBytes('PUT', '/drive-content/uploads/content', 'abc', $headers, '')->getStatusCode());
        $readOnly = $this->callBytes('PUT', '/drive-content/uploads/content', 'abc', $headers, ServerTestEnvironment::READ_ONLY_CREDENTIAL);
        $this->assertSame('READ_ONLY_CREDENTIAL', static::json($readOnly)['reasonCode'] ?? null);
        $this->assertSame(403, $this->callBytes('PUT', '/drive-content/uploads/content', 'abc', $headers, ServerTestEnvironment::OTHER_HOST_CREDENTIAL)->getStatusCode());
        $this->assertSame(200, $this->callBytes('PUT', '/drive-content/uploads/content', 'abc', $headers)->getStatusCode());
    }

    public function testWorkingCopyTokenReadsOnlyItsOwnSpace(): void
    {
        $own = $this->createSpace('agentSpace:5', ['agentDrive:account:5']);
        $other = $this->createSpace('agentSpace:6', ['agentDrive:account:6']);
        $ownClaims = static::writerClaims('account:5', ['agentDrive:account:5'], ['WRITE']);
        $otherClaims = static::writerClaims('account:6', ['agentDrive:account:6'], ['WRITE']);
        $foreignNode = $this->uploadFile((int)$other['id'], 'secret.txt', 'secret', $otherClaims)['driveNode'];
        $foreignBlobId = static::findBlobIdOfNode((int)$foreignNode['id']);
        $ownFile = $this->uploadFile((int)$own['id'], 'mine.txt', 'mine', $ownClaims)['driveNode'];
        $ownBlobId = static::findBlobIdOfNode((int)$ownFile['id']);
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $own['id'] . '/workingCopies/wc', null, $ownClaims, 'wc'))['driveWorkingCopy'];
        $grant = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/restoreGrants', ['driveBlobId' => $ownBlobId, 'fileName' => 'mine.txt'], $ownClaims))['grant'];
        $headers = ['X-Drive-Token' => (string)$grant['workingCopyToken']];
        $this->assertSame('mine', static::body($this->callBytes('GET', (string)$grant['url'], null, $headers)));
        $this->assertSame(401, $this->callBytes('GET', (string)$grant['url'], null, $headers, '')->getStatusCode(), 'the transfer proxy must add the credential');
        $foreign = $this->callBytes('GET', '/drive-content/workingCopies/blobs/' . $foreignBlobId, null, $headers);
        $this->assertSame(403, $foreign->getStatusCode(), 'a token of another space');
        $this->assertSame('TOKEN_INVALID', static::json($foreign)['reasonCode'] ?? null);
    }

    /** I14B: one call grants the restorable blobs; a blob of another space is refused, never granted */
    public function testRestoreGrantsOfManyBlobsInOneCall(): void
    {
        $own = $this->createSpace('agentSpace:7', ['agentDrive:account:7']);
        $other = $this->createSpace('agentSpace:8', ['agentDrive:account:8']);
        $ownClaims = static::writerClaims('account:7', ['agentDrive:account:7'], ['WRITE']);
        $otherClaims = static::writerClaims('account:8', ['agentDrive:account:8'], ['WRITE']);
        $foreignBlobId = static::findBlobIdOfNode((int)$this->uploadFile((int)$other['id'], 'secret.txt', 'secret', $otherClaims)['driveNode']['id']);
        $contentsByBlobId = [];
        foreach (['a.txt' => 'alpha', 'b.txt' => 'beta', 'c.txt' => 'gamma'] as $fileName => $content) {
            $contentsByBlobId[static::findBlobIdOfNode((int)$this->uploadFile((int)$own['id'], $fileName, $content, $ownClaims)['driveNode']['id'])] = $content;
        }
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $own['id'] . '/workingCopies/wc', null, $ownClaims, 'wc-batch'))['driveWorkingCopy'];
        $answer = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/restoreGrants/batch', ['driveBlobIds' => [...array_keys($contentsByBlobId), $foreignBlobId]], $ownClaims));
        $this->assertSame([$foreignBlobId], $answer['refusedDriveBlobIds']);
        $grants = $answer['grants']['elements'] ?? $answer['grants'];
        $this->assertCount(3, $grants);
        foreach ($grants as $grant) {
            $headers = ['X-Drive-Token' => (string)$grant['workingCopyToken']];
            $this->assertSame($contentsByBlobId[(int)$grant['driveBlobId']], static::body($this->callBytes('GET', (string)$grant['url'], null, $headers)));
        }
        $tooMany = $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/restoreGrants/batch', ['driveBlobIds' => range(1, 1001)], $ownClaims);
        $this->assertSame(400, $tooMany->getStatusCode());
    }

    protected static function findBlobIdOfNode(int $driveNodeId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "driveNodeId" = ? ORDER BY "id" DESC LIMIT 1', [$driveNodeId]);
    }
}
