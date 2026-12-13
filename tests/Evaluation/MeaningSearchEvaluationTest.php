<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Evaluation;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveOpenAiCompatibleTextEmbedder;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextChunker;
use PHPUnit\Framework\TestCase;

/**
 * Offline evaluation of the meaning search against a real embedder (an OpenAI-compatible `/v1/embeddings`, e.g. a local
 * Ollama): 10 files, 20 right and 20 wrong queries without a shared content word, 34 distractors
 * (`Fixtures/meaning-pairs.json`). The file vectors are built as the index builds them (a FACTS point of path, name and
 * caption; CONTENT points cut by {@see DriveTextChunker}); a file's similarity is the best of its points, as the index's
 * groups query answers it. Per variant (query instruction, target points, query language, model) it reports the right
 * file's rank-1 rate, recall@5 and @10, and how well the similarities separate right from wrong answers.
 *
 * Runs only with `DDD_CLOUDDRIVE_SERVER_EVAL_EMBEDDER_URL` (e.g. `http://127.0.0.1:11434`); models in
 * `DDD_CLOUDDRIVE_SERVER_EVAL_MODELS` (comma-separated, default `qwen3-embedding:0.6b`). Writes a table to STDERR.
 *
 * Not part of a suite: `php vendor/bin/phpunit tests/Evaluation`.
 */
class MeaningSearchEvaluationTest extends TestCase
{
    public const string TARGET_CHUNKS = 'chunks';
    public const string TARGET_FACTS = 'facts';
    public const string TARGET_MAX = 'max';

    public const string LANGUAGE_GERMAN = 'de';
    public const string LANGUAGE_ENGLISH = 'en';
    public const string LANGUAGE_BOTH = 'de+en';

    /** @var array<string, string> query instructions by variant name (method-local table) */
    public const array QUERY_PREFIXES = [
        'shipped' => DriveContentIndexSettings::DEFAULT_QUERY_PREFIX,
        'anyLanguage' => "Instruct: Given a search query in any language, retrieve files whose name, description or text match it\nQuery: ",
        'none' => '',
        'paraphrase' => "Instruct: Given a search query in any language, retrieve the documents that are about the same topic or answer it, even when they use other words\nQuery: ",
    ];

    /** @var array<string, array<string, float[]>> vectors by model and text (the run embeds each text once) */
    protected array $vectorsByModelAndText = [];

    /** @var array<string, float[]> milliseconds of single query embeds by model */
    protected array $queryEmbedMillisecondsByModel = [];

    public function testTheMeaningSearchVariantsAgainstARealEmbedder(): void
    {
        $embedderUrl = (string)getenv('DDD_CLOUDDRIVE_SERVER_EVAL_EMBEDDER_URL');
        if ($embedderUrl === '') {
            $this->markTestSkipped('Needs DDD_CLOUDDRIVE_SERVER_EVAL_EMBEDDER_URL (an OpenAI-compatible embedder).');
        }
        $models = array_values(array_filter(array_map('trim', explode(',', (string)(getenv('DDD_CLOUDDRIVE_SERVER_EVAL_MODELS') ?: 'qwen3-embedding:0.6b')))));
        $fixture = json_decode((string)file_get_contents(__DIR__ . '/Fixtures/meaning-pairs.json'), true, 512, JSON_THROW_ON_ERROR);
        $documents = $this->buildDocuments($fixture);
        $lines = ["\n[meaning evaluation] " . count($documents) . ' files, ' . count($fixture['queries']) . ' queries (20 right, 20 wrong, the rest word-like)'];
        $lines[] = str_pad('model', 22) . str_pad('prefix', 12) . str_pad('target', 8) . str_pad('lang', 7) . 'rank1  r@5  r@10  meanRank  right sim      wrong top sim  AUC   bestSplit';
        foreach ($models as $model) {
            $embedder = new DriveOpenAiCompatibleTextEmbedder(rtrim($embedderUrl, '/'), null, $model, 1024);
            $this->embedDocuments($embedder, $model, $documents);
            foreach (array_keys(self::QUERY_PREFIXES) as $prefixName) {
                foreach ([self::TARGET_MAX, self::TARGET_CHUNKS, self::TARGET_FACTS] as $target) {
                    foreach ([self::LANGUAGE_GERMAN, self::LANGUAGE_ENGLISH, self::LANGUAGE_BOTH] as $language) {
                        $lines[] = $this->evaluateVariant($embedder, $model, $documents, $fixture['queries'], $prefixName, $target, $language);
                    }
                }
            }
            $milliseconds = $this->queryEmbedMillisecondsByModel[$model] ?? [];
            sort($milliseconds);
            $lines[] = sprintf('  %s: one query embed median %.0f ms, p90 %.0f ms (%d calls)', $model, $milliseconds[intdiv(count($milliseconds), 2)] ?? 0, $milliseconds[(int)floor(count($milliseconds) * 0.9)] ?? 0, count($milliseconds));
        }
        fwrite(STDERR, implode("\n", $lines) . "\n");
        $this->assertNotEmpty($lines);
    }

    /**
     * The files as the index sees them: per file the FACTS text (path and name, a picture's caption and keywords) and
     * the CONTENT chunks of its text
     *
     * @param array<string, mixed> $fixture
     * @return array<string, array{facts: string, chunks: string[]}> by file name (method-local table)
     */
    protected function buildDocuments(array $fixture): array
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        $documents = [];
        foreach ([...$fixture['files'], ...$fixture['distractors']] as $file) {
            // as DriveContentIndexService writes the FACTS point: path / name, description, tags, then the caption
            $factsText = trim($fixture['folder'] . ' / ' . $file['name'] . "\n\n");
            if (($file['caption'] ?? null) !== null) {
                $captionLines = explode("\n", (string)$file['caption']);
                $keywords = array_pop($captionLines);
                $factsText .= "\n" . trim(implode("\n", $captionLines) . "\n\n" . $keywords);
            }
            $chunks = [];
            if (($file['text'] ?? null) !== null) {
                foreach (DriveTextChunker::chunkText(DriveDocumentText::forPages([(string)$file['text']]), $settings->chunkCharacters, $settings->chunkOverlapPercent, $settings->maxChunksPerFile)->getElements() as $driveTextChunk) {
                    $chunks[] = $driveTextChunk->text;
                }
            }
            $documents[(string)$file['name']] = ['facts' => $factsText, 'chunks' => $chunks];
        }
        return $documents;
    }

    /** @param array<string, array{facts: string, chunks: string[]}> $documents */
    protected function embedDocuments(DriveOpenAiCompatibleTextEmbedder $embedder, string $model, array $documents): void
    {
        $texts = [];
        foreach ($documents as $document) {
            $texts[] = $document['facts'];
            foreach ($document['chunks'] as $chunk) {
                $texts[] = $chunk;
            }
        }
        foreach (array_chunk(array_values(array_unique($texts)), 8) as $batch) {
            foreach ($embedder->embedTexts($batch, 300.0) as $index => $vector) {
                $this->vectorsByModelAndText[$model][$batch[$index]] = $vector;
            }
        }
    }

    /** @return float[] */
    protected function embedQuery(DriveOpenAiCompatibleTextEmbedder $embedder, string $model, string $text): array
    {
        if (!isset($this->vectorsByModelAndText[$model][$text])) {
            $startedAt = hrtime(true);
            $this->vectorsByModelAndText[$model][$text] = $embedder->embedTexts([$text], 300.0)[0];
            $this->queryEmbedMillisecondsByModel[$model][] = (hrtime(true) - $startedAt) / 1e6;
        }
        return $this->vectorsByModelAndText[$model][$text];
    }

    /**
     * @param array<string, array{facts: string, chunks: string[]}> $documents
     * @param array<int, array<string, mixed>> $queries
     */
    protected function evaluateVariant(DriveOpenAiCompatibleTextEmbedder $embedder, string $model, array $documents, array $queries, string $prefixName, string $target, string $language): string
    {
        $prefix = self::QUERY_PREFIXES[$prefixName];
        $rightRanks = [];
        $wordRanks = [];
        $rightSimilarities = [];
        $wrongTopSimilarities = [];
        foreach ($queries as $query) {
            $queryVectors = match ($language) {
                self::LANGUAGE_GERMAN => [$this->embedQuery($embedder, $model, $prefix . $query['query'])],
                self::LANGUAGE_ENGLISH => [$this->embedQuery($embedder, $model, $prefix . $query['queryEnglish'])],
                default => [$this->embedQuery($embedder, $model, $prefix . $query['query']), $this->embedQuery($embedder, $model, $prefix . $query['queryEnglish'])],
            };
            $similarities = [];
            foreach ($documents as $name => $document) {
                $targetTexts = match ($target) {
                    self::TARGET_FACTS => [$document['facts']],
                    self::TARGET_CHUNKS => $document['chunks'] !== [] ? $document['chunks'] : [$document['facts']],
                    default => [$document['facts'], ...$document['chunks']],
                };
                $best = -1.0;
                foreach ($queryVectors as $queryVector) {
                    foreach ($targetTexts as $targetText) {
                        $best = max($best, static::cosine($queryVector, $this->vectorsByModelAndText[$model][$targetText]));
                    }
                }
                $similarities[$name] = $best;
            }
            arsort($similarities);
            if ($query['kind'] === 'word') {
                $wordRanks[] = array_search($query['file'], array_keys($similarities), true) + 1;
            } elseif ($query['kind'] === 'right') {
                $rightRanks[] = array_search($query['file'], array_keys($similarities), true) + 1;
                $rightSimilarities[] = $similarities[$query['file']];
            } else {
                $wrongTopSimilarities[] = reset($similarities);
            }
        }
        $count = count($rightRanks);
        $rankOne = count(array_filter($rightRanks, static fn (int $rank): bool => $rank === 1));
        $recallFive = count(array_filter($rightRanks, static fn (int $rank): bool => $rank <= 5));
        $recallTen = count(array_filter($rightRanks, static fn (int $rank): bool => $rank <= 10));
        // AUC: the share of (right, wrong) pairs where the right file's similarity beats the wrong answer's top one
        $wins = 0.0;
        foreach ($rightSimilarities as $rightSimilarity) {
            foreach ($wrongTopSimilarities as $wrongSimilarity) {
                $wins += $rightSimilarity > $wrongSimilarity ? 1.0 : ($rightSimilarity === $wrongSimilarity ? 0.5 : 0.0);
            }
        }
        $auc = $wins / max(1, count($rightSimilarities) * count($wrongTopSimilarities));
        // the best floor: right files kept and wrong tops cut, as a share of the 40
        $bestAccuracy = 0.0;
        $bestFloor = 0.0;
        foreach ([...$rightSimilarities, ...$wrongTopSimilarities] as $floor) {
            $correct = count(array_filter($rightSimilarities, static fn (float $similarity): bool => $similarity >= $floor))
                + count(array_filter($wrongTopSimilarities, static fn (float $similarity): bool => $similarity < $floor));
            $accuracy = $correct / (count($rightSimilarities) + count($wrongTopSimilarities));
            if ($accuracy > $bestAccuracy) {
                $bestAccuracy = $accuracy;
                $bestFloor = $floor;
            }
        }
        return str_pad($model, 22) . str_pad($prefixName, 12) . str_pad($target, 8) . str_pad($language, 7)
            . sprintf('%2d/%d  %2d   %2d    %5.1f    %.3f-%.3f    %.3f-%.3f    %.2f  %.0f%% at %.3f   words rank1 %d/%d', $rankOne, $count, $recallFive, $recallTen, array_sum($rightRanks) / max(1, $count),
                min($rightSimilarities), max($rightSimilarities), min($wrongTopSimilarities), max($wrongTopSimilarities), $auc, 100 * $bestAccuracy, $bestFloor,
                count(array_filter($wordRanks, static fn (int $rank): bool => $rank === 1)), count($wordRanks));
    }

    /**
     * @param float[] $first
     * @param float[] $second
     */
    public static function cosine(array $first, array $second): float
    {
        $dot = 0.0;
        $firstNorm = 0.0;
        $secondNorm = 0.0;
        foreach ($first as $index => $value) {
            $dot += $value * $second[$index];
            $firstNorm += $value * $value;
            $secondNorm += $second[$index] * $second[$index];
        }
        return $firstNorm > 0 && $secondNorm > 0 ? $dot / sqrt($firstNorm * $secondNorm) : 0.0;
    }
}
