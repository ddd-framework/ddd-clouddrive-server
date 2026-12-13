<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Evaluation;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\CloudDriveServer\Integration\Search\ContentSearchLaneTest;

/**
 * The meaning evaluation through the whole search path (upload, index jobs, the search route) with a real embedder:
 * the fixture's files and text distractors in one space, every query with `includeBelowCut`, the rank and similarity
 * of the right file. Needs the integration environment (database, Qdrant) and `DDD_CLOUDDRIVE_SERVER_EVAL_EMBEDDER_URL`
 * (model `DDD_CLOUDDRIVE_SERVER_EVAL_MODELS`, the first one). Writes a table to STDERR.
 */
class MeaningSearchEndToEndEvaluationTest extends ContentSearchLaneTest
{
    protected function setUp(): void
    {
        $embedderUrl = (string)getenv('DDD_CLOUDDRIVE_SERVER_EVAL_EMBEDDER_URL');
        if ($embedderUrl === '') {
            $this->markTestSkipped('Needs DDD_CLOUDDRIVE_SERVER_EVAL_EMBEDDER_URL (an OpenAI-compatible embedder).');
        }
        parent::setUp();
        $this->getContentIndexService()->dropTenant();
        $model = trim(explode(',', (string)(getenv('DDD_CLOUDDRIVE_SERVER_EVAL_MODELS') ?: 'qwen3-embedding:0.6b'))[0]);
        static::setEnvironmentValue(DriveContentIndexSettings::EMBEDDER_URL_ENV_NAME, rtrim($embedderUrl, '/'));
        static::setEnvironmentValue(DriveContentIndexSettings::EMBEDDER_QUERY_URL_ENV_NAME, rtrim($embedderUrl, '/'));
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.model', $model);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.dimensions', 1024);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.queryPrefix', (string)(getenv('DDD_CLOUDDRIVE_SERVER_EVAL_QUERY_PREFIX') ?: DriveContentIndexSettings::DEFAULT_QUERY_PREFIX));
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.denseScoreThreshold', DriveContentIndexSettings::DEFAULT_DENSE_SCORE_THRESHOLD);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.meaningDeadlineMilliseconds', 30000);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.queryTimeoutSeconds', 30);
        $this->getContentIndexService()->provisionTenant();
    }

    public function testTheRightFilesRankThroughTheSearchPath(): void
    {
        $fixture = json_decode((string)file_get_contents(__DIR__ . '/Fixtures/meaning-pairs.json'), true, 512, JSON_THROW_ON_ERROR);
        $space = $this->createSpace('evaluation', ['evaluation']);
        $claims = static::writerClaims('account:1', ['evaluation']);
        foreach ([...$fixture['files'], ...$fixture['distractors']] as $file) {
            if (($file['text'] ?? null) !== null) {
                $this->uploadFile((int)$space['id'], $file['name'], $file['text'], $claims, [], 'evaluation');
            }
        }
        $this->runIndexJobs();
        $lines = ["\n[meaning end to end] rank and similarity of the right file, the first hit"];
        $rankOne = 0;
        foreach ($fixture['queries'] as $query) {
            if ($query['kind'] !== 'right') {
                continue;
            }
            $answer = static::json($this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/search?limit=50&inContent=true&includeBelowCut=true&recognizeFilters=false&autoCorrect=false&query=' . rawurlencode($query['query']), null, $claims));
            $items = static::elements($answer['items']);
            $rank = array_search($query['file'], array_column($items, 'name'), true);
            $rankOne += $rank === 0 ? 1 : 0;
            $lines[] = sprintf('%-48s %-10s rank %-4s %s   first %s %s', mb_substr($query['query'], 0, 46), $query['file'], $rank === false ? '-' : (string)($rank + 1),
                $rank === false ? '' : (string)($items[$rank]['meaningSimilarity'] ?? ''), $items[0]['name'] ?? '-', (string)($items[0]['meaningSimilarity'] ?? ''));
        }
        $lines[] = "rank 1: {$rankOne}/20";
        fwrite(STDERR, implode("\n", $lines) . "\n");
        $this->assertGreaterThan(0, $rankOne);
    }
}
