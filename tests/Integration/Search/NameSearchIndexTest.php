<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Search;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * S0: the name search's predicate and the trigram index on `nameFolded` are one expression (`ddd_fold(nameFolded)
 * COLLATE "C"`), so PostgreSQL can answer `LIKE '%word%'` from the index; the hits stay those of the plain LIKE, also
 * for a word inside a name, accents and case; `origin` narrows a search over several spaces.
 */
class NameSearchIndexTest extends ServerApiTestCase
{
    public function testTheNameSearchCanUseTheTrigramIndexAndFindsInnerWords(): void
    {
        $space = $this->createSpace('names', ['names']);
        $claims = static::writerClaims('account:1', ['names']);
        foreach (['Quarterly Report 2026.pdf' => 'q', 'Äpfel und Birnen.txt' => 'a', 'notes.md' => 'n'] as $name => $content) {
            $uploaded = $this->uploadFile((int)$space['id'], 'up-' . md5($name) . '.dat', $content, $claims, [], 'names');
            $renamed = $this->callApi('POST', '/api/drive/nodes/' . $uploaded['driveNode']['id'] . '/move', ['name' => $name], $claims, 'rename-' . md5($name));
            $this->assertSame(200, $renamed->getStatusCode(), (string)$renamed->getContent());
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $indexName = $connection->fetchOne(
            "SELECT indexname FROM pg_indexes WHERE tablename = 'DriveNodes' AND indexdef LIKE '%gin_trgm_ops%' AND indexdef LIKE '%nameFolded%'"
        );
        $this->assertIsString($indexName, 'the trigram index on nameFolded exists');

        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DriveNodes::getService();
        $repoClass = $driveNodesService->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        DriveNodesService::applyNameSearch($queryBuilder, $alias, 'port');
        $query = $queryBuilder->getQuery();
        $sql = $query->getSQL();
        $this->assertStringContainsString('ddd_fold(', $sql);
        $parameters = [];
        foreach ($query->getParameters() as $parameter) {
            $parameters[] = $parameter->getValue();
        }
        $connection->beginTransaction();
        try {
            $connection->executeStatement('SET LOCAL enable_seqscan = off');
            $plan = implode("\n", $connection->fetchFirstColumn('EXPLAIN ' . $sql, $parameters));
        } finally {
            $connection->rollBack();
        }
        $this->assertStringContainsString((string)$indexName, $plan, "the plan uses the trigram index:\n" . $plan);

        $search = fn (string $query): array => array_column(static::elements(static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?query=' . rawurlencode($query), null, $claims))['driveNodes']), 'name');
        $this->assertSame(['Quarterly Report 2026.pdf'], $search('port'), 'a word inside a name');
        $this->assertSame(['Quarterly Report 2026.pdf'], $search('2026 quarter'), 'every word, any order');
        $this->assertSame(['Äpfel und Birnen.txt'], $search('APFEL'), 'case and accents do not matter');
        $this->assertSame([], $search('100%'), 'a percent sign is a character, not a wildcard');
        $this->assertSame(['notes.md'], $search('es.m'), 'a dot is a character');
    }

    public function testOriginNarrowsASearchOverSeveralSpaces(): void
    {
        $space = $this->createSpace('origins', ['origins']);
        $claims = static::writerClaims('account:1', ['origins']);
        $uploaded = $this->uploadFile((int)$space['id'], 'plan-upload.txt', 'u', $claims, [], 'origins-upload');
        $byAgent = $this->uploadFile((int)$space['id'], 'plan-agent.txt', 'a', $claims, [], 'origins-agent');
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveNodes" SET "origin" = ? WHERE "id" = ?', ['AGENT', $byAgent['driveNode']['id']]);
        $all = array_column(static::elements(static::json($this->callApi('GET', '/api/drive/search?query=plan', null, $claims))['items'] ?? null), 'name');
        sort($all);
        $this->assertSame(['plan-agent.txt', 'plan-upload.txt'], $all);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $origins = $connection->fetchAllKeyValue('SELECT "id", "origin" FROM "DriveNodes" WHERE "id" IN (?, ?)', [$uploaded['driveNode']['id'], $byAgent['driveNode']['id']]);
        $this->assertNotSame($origins[$uploaded['driveNode']['id']] ?? null, $origins[$byAgent['driveNode']['id']] ?? null, 'the two files differ in origin');
        $agentHits = array_column(static::elements(static::json($this->callApi('GET', '/api/drive/search?query=plan&origin=AGENT', null, $claims))['items'] ?? null), 'name');
        $this->assertSame(['plan-agent.txt'], $agentHits);
    }
}
