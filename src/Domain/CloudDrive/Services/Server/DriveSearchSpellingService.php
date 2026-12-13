<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use Throwable;

/**
 * A close spelling of a search's words from the names of the searched spaces (`didYouMean`, `autoCorrect`): per query
 * word the names whose trigrams come closest (pg_trgm `word_similarity`, served by the trigram index of the name
 * search on `ddd_fold(nameFolded) COLLATE "C"`), then the closest word inside them by edit distance. Only names are
 * asked: the content index keeps hashed words, which have no spelling to offer (a misspelled content word still
 * finds its file by meaning). Live, non-system nodes of the given spaces only; the caller reads every one.
 */
class DriveSearchSpellingService extends Service
{
    /** Names read per query word */
    public const int CANDIDATE_NAMES_PER_WORD = 20;

    /** Query words corrected at most */
    public const int MAX_WORDS = 6;

    /** The least word similarity when no setting names one */
    public const float DEFAULT_MIN_WORD_SIMILARITY = 0.5;

    public const int DEFAULT_MIN_WORD_LENGTH = 4;

    /**
     * The query with its misspelled words replaced by the closest name words, null when no word changes, spelling is
     * off (`search.spelling.enabled`) or the lookup fails (never an error: the search answers without a suggestion)
     *
     * @param int[] $driveSpaceIds
     */
    public function findCorrectedQuery(string $query, array $driveSpaceIds): ?string
    {
        if ($driveSpaceIds === [] || !static::isSpellingEnabled()) {
            return null;
        }
        $minWordLength = (int)(static::readSetting('minWordLength') ?? static::DEFAULT_MIN_WORD_LENGTH);
        $minWordSimilarity = max(0.1, min(1.0, (float)(static::readSetting('minWordSimilarity') ?? static::DEFAULT_MIN_WORD_SIMILARITY)));
        $originalWords = array_values(array_filter(preg_split('/\s+/u', trim($query)) ?: [], static fn (string $word): bool => $word !== ''));
        $correctedWords = $originalWords;
        $isChanged = false;
        try {
            foreach (array_slice($originalWords, 0, static::MAX_WORDS, true) as $wordIndex => $originalWord) {
                $foldedWord = DriveNode::foldName($originalWord);
                if (mb_strlen($foldedWord) < $minWordLength || preg_match('/^[\p{L}\p{N}]+$/u', $foldedWord) !== 1) {
                    continue;
                }
                $closestWord = static::findClosestWord($foldedWord, $this->findCandidateNames($foldedWord, $driveSpaceIds, $minWordSimilarity));
                if ($closestWord !== null && $closestWord !== $foldedWord) {
                    $correctedWords[$wordIndex] = $closestWord;
                    $isChanged = true;
                }
            }
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] spelling lookup failed: ' . substr($throwable->getMessage(), 0, 300));
            return null;
        }
        return $isChanged ? implode(' ', $correctedWords) : null;
    }

    /**
     * The folded names closest to a folded word (pg_trgm word similarity at least `$minWordSimilarity`, best first).
     * The threshold is set for this statement's transaction only (`set_config(…, true)`), so a pooled connection
     * keeps its own.
     *
     * @param int[] $driveSpaceIds
     * @return string[]
     */
    protected function findCandidateNames(string $foldedWord, array $driveSpaceIds, float $minWordSimilarity): array
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $nodesTable = DBDriveNodeModel::getTableName();
        return $connection->transactional(static function () use ($connection, $nodesTable, $foldedWord, $driveSpaceIds, $minWordSimilarity): array {
            $connection->executeQuery("SELECT set_config('pg_trgm.word_similarity_threshold', ?, true)", [(string)$minWordSimilarity]);
            $rows = $connection->fetchFirstColumn(
                'SELECT "nameFolded" FROM "' . $nodesTable . '"'
                . ' WHERE "driveSpaceId" = ANY(CAST(? AS bigint[])) AND "trashedAt" IS NULL AND "parentNodeId" IS NOT NULL AND "isSystem" = false'
                . ' AND ddd_fold(?) <% (ddd_fold("nameFolded") COLLATE "C")'
                . ' ORDER BY word_similarity(ddd_fold(?), (ddd_fold("nameFolded") COLLATE "C")) DESC LIMIT ' . static::CANDIDATE_NAMES_PER_WORD,
                ['{' . implode(',', array_map('intval', $driveSpaceIds)) . '}', $foldedWord, $foldedWord]
            );
            return array_map('strval', $rows);
        });
    }

    /**
     * The word of the names closest to a folded word by edit distance (at most a quarter of its letters, at least
     * one; ties: the more frequent, then the shorter); the word itself when a name holds it; null when none is close
     *
     * @param string[] $candidateNames
     */
    public static function findClosestWord(string $foldedWord, array $candidateNames): ?string
    {
        $maxDistance = max(1, intdiv(mb_strlen($foldedWord), 4));
        $occurrencesByWord = [];
        foreach ($candidateNames as $candidateName) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', DriveNode::foldName($candidateName)) ?: [] as $nameWord) {
                if ($nameWord !== '') {
                    $occurrencesByWord[$nameWord] = ($occurrencesByWord[$nameWord] ?? 0) + 1;
                }
            }
        }
        if (isset($occurrencesByWord[$foldedWord])) {
            return $foldedWord;
        }
        $closestWord = null;
        $closestRank = null;
        foreach ($occurrencesByWord as $nameWord => $occurrences) {
            $nameWord = (string)$nameWord;
            if (abs(strlen($nameWord) - strlen($foldedWord)) > $maxDistance) {
                continue;
            }
            $distance = levenshtein($foldedWord, $nameWord);
            if ($distance > $maxDistance) {
                continue;
            }
            $rank = [$distance, -$occurrences, strlen($nameWord), $nameWord];
            if ($closestRank === null || $rank < $closestRank) {
                $closestRank = $rank;
                $closestWord = $nameWord;
            }
        }
        return $closestWord;
    }

    public static function isSpellingEnabled(): bool
    {
        return static::readSetting('enabled') !== false;
    }

    protected static function readSetting(string $name): mixed
    {
        try {
            return DriveServerSettings::get('settings.search.spelling.' . $name);
        } catch (Throwable) {
            return null;
        }
    }
}
