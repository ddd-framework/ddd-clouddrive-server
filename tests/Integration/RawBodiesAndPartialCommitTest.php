<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveTransactionsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * The byte routes never read their body as JSON, and a work that fails inside the request's transaction leaves that
 * transaction usable (savepoint).
 */
class RawBodiesAndPartialCommitTest extends ServerApiTestCase
{
    public function testAStagedFileWhoseContentIsAJsonObjectIsStoredAsItsBytes(): void
    {
        $space = $this->createSpace('agentSpace:21', ['agentDrive:account:21']);
        $claims = static::writerClaims('account:21', ['agentDrive:account:21'], ['WRITE']);
        $content = '{"driveBlobId":987654321,"partNumber":7}';
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $space['id'] . '/workingCopies/wc', null, $claims, 'wc'))['driveWorkingCopy'];
        $staged = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/stage', ['changes' => [['path' => 'data.json', 'changeKind' => 'ADDED', 'sizeBytes' => strlen($content), 'contentType' => 'application/json']]], $claims, 'stage'));
        $stagedBlob = static::elements($staged['stagedUploads'])[0]['stagedBlob'];
        $put = $this->callBytes('PUT', (string)$stagedBlob['contentUrl'], $content, ['X-Drive-Token' => (string)$stagedBlob['workingCopyToken'], 'Content-Type' => 'application/json']);
        $this->assertSame(200, $put->getStatusCode(), (string)$put->getContent());
        $complete = $this->callBytes('POST', (string)$stagedBlob['completeUrl'], null, ['X-Drive-Token' => (string)$stagedBlob['workingCopyToken']]);
        $this->assertSame('STAGED', static::json($complete)['driveBlob']['state'] ?? null, (string)$complete->getContent());
        $grant = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/restoreGrants', ['driveBlobId' => $stagedBlob['driveBlobId'], 'fileName' => 'data.json'], $claims))['grant'];
        $this->assertSame($content, static::body($this->callBytes('GET', (string)$grant['url'], null, ['X-Drive-Token' => (string)$grant['workingCopyToken']])));
    }

    public function testACommitWithAnEntryWhoseContentNeverArrivedCommitsTheOthers(): void
    {
        $space = $this->createSpace('agentSpace:22', ['agentDrive:account:22']);
        $claims = static::writerClaims('account:22', ['agentDrive:account:22'], ['WRITE']);
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $space['id'] . '/workingCopies/wc', null, $claims, 'wc'))['driveWorkingCopy'];
        $staged = static::json($this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/stage', ['changes' => [
            ['path' => 'arrived.txt', 'changeKind' => 'ADDED', 'sizeBytes' => 2, 'contentType' => 'text/plain'],
            ['path' => 'missing.txt', 'changeKind' => 'ADDED', 'sizeBytes' => 2, 'contentType' => 'text/plain'],
        ]], $claims, 'stage'));
        $arrivedBlob = static::elements($staged['stagedUploads'])[0]['stagedBlob'];
        $this->callBytes('PUT', (string)$arrivedBlob['contentUrl'], 'ok', ['X-Drive-Token' => (string)$arrivedBlob['workingCopyToken']]);
        $commit = $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopy['id'] . '/commit', ['message' => 'partial'], $claims, 'commit');
        $this->assertSame(200, $commit->getStatusCode(), (string)$commit->getContent());
        $this->assertSame(['arrived.txt'], array_column(static::elements(static::json($commit)['result']['committedFiles']), 'path'));
    }

    public function testAFailedWorkInsideAnOpenTransactionLeavesItCommittable(): void
    {
        /** @var DriveTransactionsService $driveTransactionsService */
        $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        try {
            try {
                $driveTransactionsService->runInTransaction(static fn() => throw new BadRequestException('nothing arrived'));
                $this->fail('the work throws');
            } catch (BadRequestException) {
            }
            $this->assertFalse($connection->isRollbackOnly());
            $this->assertSame(1, (int)$connection->fetchOne('SELECT 1'));
            $connection->commit();
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }
}
