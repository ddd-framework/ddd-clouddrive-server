<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Repo\DB\Server\Changes\DBDriveChangeEventModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopyModel;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;

/**
 * The cursor of a working copy's change feed (I11, I13) is the space's `spaceSeq`, never the id of a change event: the
 * ids count over every space, so a cursor set to an id runs ahead of the space's sequence and every later change of the
 * space is left out of the feed. A cursor beyond the sequence (stored by the feed up to 1.0.1) is repaired to the
 * `spaceSeq` of the newest event of the space up to that id when the working copy is read.
 */
class WorkingCopyChangeCursorTest extends ServerApiTestCase
{
    public function testAChangeAfterAnAcknowledgedPullIsInTheFeed(): void
    {
        [$ownDrive, $claims, $workingCopyId] = $this->createOwnDriveWithBusyNeighbour('cursor-1');
        $this->uploadFile((int)$ownDrive['id'], 'first.txt', 'first', $claims, [], 'cursor-1-first');

        $firstPull = $this->readChanges($workingCopyId, $this->readCursor($workingCopyId), $claims);
        $this->assertSame(['first.txt'], static::findChangedPaths($firstPull));
        $spaceSeq = $this->readSpaceSeq((int)$ownDrive['id'], $claims);
        $this->assertSame($spaceSeq, (int)$firstPull['changes']['toCursor'], 'the feed answers the space\'s sequence, not an event id');
        $this->acknowledge($workingCopyId, (int)$firstPull['changes']['toCursor'], $claims, 'cursor-1-ack-1');

        $this->uploadFile((int)$ownDrive['id'], 'logo.png', 'png bytes', $claims, [], 'cursor-1-logo');
        $secondPull = $this->readChanges($workingCopyId, $this->readCursor($workingCopyId), $claims);
        $this->assertSame(['logo.png'], static::findChangedPaths($secondPull), 'a file written after the acknowledged pull reaches the next pull');
    }

    public function testACursorBeyondTheSpaceSequenceIsRepairedOnRead(): void
    {
        [$ownDrive, $claims, $workingCopyId] = $this->createOwnDriveWithBusyNeighbour('cursor-2');
        $this->uploadFile((int)$ownDrive['id'], 'before.txt', 'before', $claims, [], 'cursor-2-before');
        $connection = EntityManagerFactory::getInstance()->getConnection();
        [$newestEventId, $newestSpaceSeq] = array_map('intval', array_values((array)$connection->fetchAssociative(
            'SELECT MAX("id") AS "eventId", MAX("spaceSeq") AS "spaceSeq" FROM "' . DBDriveChangeEventModel::getTableName() . '" WHERE "driveSpaceId" = ?',
            [(int)$ownDrive['id']]
        )));
        $this->assertGreaterThan($newestSpaceSeq, $newestEventId, 'the neighbour\'s changes put the event ids ahead of the space\'s sequence');
        // what an acknowledged pull stored up to 1.0.1: the id of the newest event it read
        $connection->executeStatement('UPDATE "' . DBDriveWorkingCopyModel::getTableName() . '" SET "changeCursor" = ? WHERE "id" = ?', [$newestEventId, $workingCopyId]);

        $this->uploadFile((int)$ownDrive['id'], 'after.txt', 'after', $claims, [], 'cursor-2-after');
        $this->assertSame(['after.txt'], static::findChangedPaths($this->readChanges($workingCopyId, $newestEventId, $claims)), 'a client that still sends the old cursor gets the changes after it');
        $this->assertSame($newestSpaceSeq, $this->readCursor($workingCopyId), 'I5 answers the repaired cursor');
        $this->assertSame($newestSpaceSeq, (int)$connection->fetchOne('SELECT "changeCursor" FROM "' . DBDriveWorkingCopyModel::getTableName() . '" WHERE "id" = ?', [$workingCopyId]), 'and stores it');

        $spaceSeq = $this->readSpaceSeq((int)$ownDrive['id'], $claims);
        $acknowledged = static::json($this->acknowledge($workingCopyId, $spaceSeq + 1000, $claims, 'cursor-2-ack'));
        $this->assertSame($spaceSeq, (int)$acknowledged['driveWorkingCopy']['changeCursor'], 'an acknowledgement never moves the cursor past the space\'s sequence');
    }

    public function testAReadOnlyReadRepairsInTheAnswerAndWritesNothing(): void
    {
        [$ownDrive, $claims, $workingCopyId] = $this->createOwnDriveWithBusyNeighbour('cursor-3');
        $this->uploadFile((int)$ownDrive['id'], 'before.txt', 'before', $claims, [], 'cursor-3-before');
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $newestEventId = (int)$connection->fetchOne('SELECT MAX("id") FROM "' . DBDriveChangeEventModel::getTableName() . '" WHERE "driveSpaceId" = ?', [(int)$ownDrive['id']]);
        $spaceSeq = $this->readSpaceSeq((int)$ownDrive['id'], $claims);
        $this->assertGreaterThan($spaceSeq, $newestEventId);
        $connection->executeStatement('UPDATE "' . DBDriveWorkingCopyModel::getTableName() . '" SET "changeCursor" = ? WHERE "id" = ?', [$newestEventId, $workingCopyId]);

        $readOnly = $this->callApi('GET', '/api/drive/workingCopies/' . $workingCopyId, null, static::systemClaims(), credential: ServerTestEnvironment::READ_ONLY_CREDENTIAL);
        $this->assertSame(200, $readOnly->getStatusCode(), (string)$readOnly->getContent());
        $this->assertSame($spaceSeq, (int)static::json($readOnly)['driveWorkingCopy']['changeCursor'], 'the answer carries the repaired cursor');
        $changes = $this->callApi('GET', '/api/drive/workingCopies/' . $workingCopyId . '/changes', null, $claims, credential: ServerTestEnvironment::READ_ONLY_CREDENTIAL);
        $this->assertSame(200, $changes->getStatusCode(), (string)$changes->getContent());
        $this->assertSame($spaceSeq, (int)static::json($changes)['changes']['fromCursor']);
        $this->assertSame($newestEventId, (int)$connection->fetchOne('SELECT "changeCursor" FROM "' . DBDriveWorkingCopyModel::getTableName() . '" WHERE "id" = ?', [$workingCopyId]), 'a READ_ONLY credential writes nothing');
    }

    public function testACursorAtTheSpaceSequenceAndASpaceWithoutEventsStayAsTheyAre(): void
    {
        [$ownDrive, $claims, $workingCopyId] = $this->createOwnDriveWithBusyNeighbour('cursor-4');
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $this->assertSame(0, $this->readSpaceSeq((int)$ownDrive['id'], $claims), 'the own drive has no change yet');
        // an event id stored for a space without events: no event of the space up to it, the cursor becomes 0
        $connection->executeStatement('UPDATE "' . DBDriveWorkingCopyModel::getTableName() . '" SET "changeCursor" = ? WHERE "id" = ?', [999, $workingCopyId]);
        $this->assertSame(0, $this->readCursor($workingCopyId));
        $this->assertSame([], static::findChangedPaths($this->readChanges($workingCopyId, 0, $claims)));

        $this->uploadFile((int)$ownDrive['id'], 'only.txt', 'only', $claims, [], 'cursor-4-only');
        $spaceSeq = $this->readSpaceSeq((int)$ownDrive['id'], $claims);
        $this->acknowledge($workingCopyId, $spaceSeq, $claims, 'cursor-4-ack');
        $this->assertSame($spaceSeq, $this->readCursor($workingCopyId), 'a cursor equal to the space\'s sequence stays');
        $this->assertSame($spaceSeq, (int)$connection->fetchOne('SELECT "changeCursor" FROM "' . DBDriveWorkingCopyModel::getTableName() . '" WHERE "id" = ?', [$workingCopyId]));
        $this->assertSame($spaceSeq, (int)$this->readChanges($workingCopyId, $spaceSeq, $claims)['changes']['toCursor'], 'nothing new after it');
    }

    /**
     * The own drive of a sandbox, its working copy, and a second space with more changes, so the event ids of the
     * own drive run ahead of its sequence (as on every host with more than one space).
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: int}
     */
    protected function createOwnDriveWithBusyNeighbour(string $keyPrefix): array
    {
        $neighbour = $this->createSpace('library-' . $keyPrefix, ['library-' . $keyPrefix]);
        $ownDrive = $this->createSpace('agentSpace-' . $keyPrefix, ['agentDrive-' . $keyPrefix]);
        $claims = static::writerClaims('account:1', ['library-' . $keyPrefix, 'agentDrive-' . $keyPrefix], ['WRITE']);
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $this->uploadFile((int)$neighbour['id'], $name . '.txt', $name, $claims, [], $keyPrefix . '-neighbour-' . $name);
        }
        $workingCopy = static::json($this->callApi('PUT', '/api/drive/spaces/' . $ownDrive['id'] . '/workingCopies/sandbox', null, $claims, $keyPrefix . '-wc'))['driveWorkingCopy'];
        return [$ownDrive, $claims, (int)$workingCopy['id']];
    }

    /** @return array<string, mixed> */
    protected function readChanges(int $workingCopyId, int $after, array $claims): array
    {
        $response = $this->callApi('GET', '/api/drive/workingCopies/' . $workingCopyId . '/changes?after=' . $after, null, $claims);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        return static::json($response);
    }

    protected function readCursor(int $workingCopyId): int
    {
        return (int)static::json($this->callApi('GET', '/api/drive/workingCopies/' . $workingCopyId, null, static::systemClaims()))['driveWorkingCopy']['changeCursor'];
    }

    protected function readSpaceSeq(int $driveSpaceId, array $claims): int
    {
        return (int)static::json($this->callApi('GET', '/api/drive/spaces/' . $driveSpaceId . '/changeSequence', null, $claims))['spaceSeq'];
    }

    protected function acknowledge(int $workingCopyId, int $toCursor, array $claims, string $operationKey): \Symfony\Component\HttpFoundation\Response
    {
        $response = $this->callApi('POST', '/api/drive/workingCopies/' . $workingCopyId . '/acknowledge', ['toCursor' => $toCursor], $claims, $operationKey);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        return $response;
    }

    /**
     * The paths of the changed files of an I11 answer, folders left out
     *
     * @param array<string, mixed> $changesAnswer
     * @return string[]
     */
    protected static function findChangedPaths(array $changesAnswer): array
    {
        $paths = [];
        foreach (static::elements($changesAnswer['changes']['changedFiles'] ?? null) as $changedFile) {
            if (($changedFile['versionId'] ?? null) !== null) {
                $paths[] = (string)$changedFile['path'];
            }
        }
        sort($paths);
        return $paths;
    }
}
