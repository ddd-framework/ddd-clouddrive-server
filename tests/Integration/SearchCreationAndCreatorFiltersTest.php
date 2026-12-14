<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * The creation window (`createdFrom`, `createdTo`), the creator (`uploadedBy`, `createdByMe`) and `origin` in the name
 * search of one space (C3) and of every space (C4): the same hits on both routes, named in `supportedSearchFilters`,
 * a bad day answers 400 on C4 as on C1.
 */
class SearchCreationAndCreatorFiltersTest extends ServerApiTestCase
{
    protected int $driveSpaceId;

    protected string $scopeKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scopeKey = 'created-filters-' . bin2hex(random_bytes(4));
        $this->driveSpaceId = (int)$this->createSpace($this->scopeKey, [$this->scopeKey])['id'];
        $olderNodeId = (int)$this->uploadFile($this->driveSpaceId, 'alpha-report.txt', 'older upload', static::writerClaims('account:1', [$this->scopeKey]), [], 'cf1')['driveNode']['id'];
        $this->uploadFile($this->driveSpaceId, 'beta-report.txt', 'newer agent file', static::writerClaims('account:2', [$this->scopeKey]), ['fileWrite' => ['origin' => 'AGENT']], 'cf2');
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "DriveNodes" SET "created" = NOW() - INTERVAL \'40 days\' WHERE "id" = ?',
            [$olderNodeId]
        );
    }

    /** @return string[] the names of a search's hits, sorted */
    protected function namesOf(string $path, string $principalKey = 'account:2'): array
    {
        $response = $this->callApi('GET', $path, null, static::writerClaims($principalKey, [$this->scopeKey]));
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
        $names = array_map(static fn (array $item): string => (string)$item['name'], static::elements(static::json($response)['items']));
        sort($names);
        return $names;
    }

    /** @return string[] the names on C3 and on C4 (narrowed to the space), which must agree */
    protected function namesOnBothRoutes(string $filterQuery, string $principalKey = 'account:2'): array
    {
        $spaceNames = $this->namesOf('/api/drive/spaces/' . $this->driveSpaceId . '/search?query=report&' . $filterQuery, $principalKey);
        $acrossNames = $this->namesOf('/api/drive/search?query=report&spaceIds=' . $this->driveSpaceId . '&' . $filterQuery, $principalKey);
        $this->assertSame($spaceNames, $acrossNames, 'C3 and C4 apply the same filter: ' . $filterQuery);
        return $acrossNames;
    }

    public function testTheCreationWindowTheCreatorAndTheOriginNarrowBothSearchRoutes(): void
    {
        $tenDaysAgo = gmdate('Y-m-d', time() - 10 * 86400);
        $this->assertSame(['alpha-report.txt', 'beta-report.txt'], $this->namesOnBothRoutes('limit=50'));
        $this->assertSame(['beta-report.txt'], $this->namesOnBothRoutes('createdFrom=' . $tenDaysAgo));
        $this->assertSame(['alpha-report.txt'], $this->namesOnBothRoutes('createdTo=' . $tenDaysAgo));
        $this->assertSame(['alpha-report.txt'], $this->namesOnBothRoutes('uploadedBy=account:1'));
        $this->assertSame(['beta-report.txt'], $this->namesOnBothRoutes('createdByMe=true'));
        $this->assertSame(['alpha-report.txt'], $this->namesOnBothRoutes('createdByMe=true', 'account:1'));
        $this->assertSame(['beta-report.txt'], $this->namesOnBothRoutes('origin=AGENT'));
        $this->assertSame([], $this->namesOnBothRoutes('origin=AGENT&uploadedBy=account:1'));
    }

    public function testAFilterWithoutWordsIsASearchAndTheAnswerNamesTheFilters(): void
    {
        $answer = static::json($this->callApi('GET', '/api/drive/search?spaceIds=' . $this->driveSpaceId . '&uploadedBy=account:1', null, static::writerClaims('account:2', [$this->scopeKey])));
        $this->assertSame(['alpha-report.txt'], array_map(static fn (array $item): string => (string)$item['name'], static::elements($answer['items'])));
        foreach (['createdFrom', 'createdTo', 'uploadedBy', 'createdByMe', 'origin'] as $filterName) {
            $this->assertContains($filterName, $answer['supportedSearchFilters']);
            $this->assertNotContains($filterName, $answer['unsupportedFilters']);
        }
    }

    public function testABadDayOrOriginAnswers400OnTheSearchOverSpaces(): void
    {
        $claims = static::writerClaims('account:2', [$this->scopeKey]);
        foreach (['createdFrom=yesterday', 'createdTo=14.12.2026', 'origin=ROBOT'] as $badFilter) {
            $response = $this->callApi('GET', '/api/drive/search?query=report&' . $badFilter, null, $claims);
            $this->assertSame(400, $response->getStatusCode(), $badFilter . ': ' . $response->getContent());
        }
    }
}
