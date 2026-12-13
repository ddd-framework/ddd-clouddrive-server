<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveSparseVector;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Transliterator;

/**
 * The sparse vector of a text (exact words: names, numbers, codes): words folded like names (lower case, accents
 * off), each a term id from its hash, weighted by a saturated term frequency (BM25's tf part; the engine adds the IDF
 * with `modifier: idf`). A word inside a compound is not split: "Stadtradeln" finds "Stadtradeln", not "Radeln".
 */
#[Exclude]
class DriveSparseTextEncoder
{
    /** BM25 k1 */
    public const float TERM_FREQUENCY_SATURATION = 1.2;

    public const int MAX_TOKEN_CHARACTERS = 64;

    /**
     * Function words of German and English (folded like the tokens): never a word match of a query. Documents keep
     * them (no reindex); a query without them matches only by its content words.
     */
    public const array QUERY_STOP_WORDS = [
        // German
        'aber', 'alle', 'als', 'also', 'am', 'an', 'auch', 'auf', 'aus', 'bei', 'bin', 'bis', 'bist', 'da', 'damit',
        'dann', 'das', 'dass', 'dem', 'den', 'denn', 'der', 'des', 'die', 'dies', 'diese', 'diesem', 'diesen', 'dieser',
        'dieses', 'doch', 'du', 'durch', 'ein', 'eine', 'einem', 'einen', 'einer', 'eines', 'er', 'es', 'etwas', 'fur',
        'hat', 'hatte', 'hier', 'ich', 'ihr', 'ihre', 'im', 'in', 'ist', 'ja', 'jetzt', 'kann', 'kein', 'keine', 'man',
        'mit', 'nach', 'nicht', 'noch', 'nur', 'ob', 'oder', 'ohne', 'sein', 'seine', 'sich', 'sie', 'sind', 'so',
        'uber', 'um', 'und', 'uns', 'unter', 'vom', 'von', 'vor', 'war', 'was', 'wann', 'weil', 'welche', 'wenn', 'wer',
        'werden', 'wie', 'wir', 'wird', 'wo', 'zu', 'zum', 'zur',
        // German verbs and fillers of questions ("Was gibt es …?", "Wo finde ich …?")
        'gab', 'geben', 'gibt', 'gibts', 'habe', 'haben', 'hast', 'kannst', 'konnen', 'mochte', 'muss', 'mussen', 'soll',
        'sollen', 'wurde', 'wurden', 'worden', 'gewesen', 'mein', 'meine', 'meinen', 'meiner', 'dein', 'deine', 'sehr',
        'mehr', 'viel', 'viele', 'schon', 'immer', 'wieder', 'finde', 'finden', 'zeig', 'zeige',
        // English
        'about', 'all', 'an', 'and', 'any', 'are', 'as', 'at', 'be', 'been', 'but', 'by', 'can', 'did', 'do', 'does',
        'for', 'from', 'had', 'has', 'have', 'he', 'her', 'his', 'how', 'if', 'in', 'into', 'is', 'it', 'its', 'me',
        'my', 'no', 'not', 'of', 'on', 'or', 'our', 'she', 'so', 'than', 'that', 'the', 'their', 'them', 'then',
        'there', 'these', 'they', 'this', 'to', 'was', 'we', 'were', 'what', 'when', 'where', 'which', 'who', 'why',
        'will', 'with', 'you', 'your',
        'find', 'show', 'get', 'there', 'some',
    ];

    /**
     * The content words of a search query: folded, without {@see QUERY_STOP_WORDS}, each once, in query order; a query
     * of function words only keeps its words (a search for "the who" still has words)
     *
     * @return string[]
     */
    public static function findQueryContentTokens(string $query): array
    {
        $stopWords = array_flip(self::QUERY_STOP_WORDS);
        $tokens = array_values(array_unique(static::tokenize($query)));
        $contentTokens = array_values(array_filter($tokens, static fn (string $token): bool => !isset($stopWords[$token])));
        return $contentTokens !== [] ? $contentTokens : $tokens;
    }

    /** The sparse vector of a search query: its words without {@see QUERY_STOP_WORDS} (a function word is no match) */
    public static function encodeQuery(string $query): DriveSparseVector
    {
        $stopWords = array_flip(self::QUERY_STOP_WORDS);
        $contentTokens = array_values(array_filter(static::tokenize($query), static fn (string $token): bool => !isset($stopWords[$token])));
        return static::encodeTokens($contentTokens);
    }

    public static function encode(string $text): DriveSparseVector
    {
        return static::encodeTokens(static::tokenize($text));
    }

    /** @param string[] $tokens folded tokens */
    public static function encodeTokens(array $tokens): DriveSparseVector
    {
        $termFrequencies = [];
        foreach ($tokens as $token) {
            $termId = static::findTermId($token);
            $termFrequencies[$termId] = ($termFrequencies[$termId] ?? 0) + 1;
        }
        ksort($termFrequencies);
        $driveSparseVector = new DriveSparseVector();
        foreach ($termFrequencies as $termId => $termFrequency) {
            $driveSparseVector->indices[] = (int)$termId;
            $driveSparseVector->values[] = round($termFrequency * (self::TERM_FREQUENCY_SATURATION + 1) / ($termFrequency + self::TERM_FREQUENCY_SATURATION), 4);
        }
        return $driveSparseVector;
    }

    /**
     * The folded words of a text: letters and digits, lower case, accents off; one character words are dropped
     * except digits.
     *
     * @return string[]
     */
    public static function tokenize(string $text): array
    {
        $folded = mb_strtolower($text);
        $transliterator = Transliterator::create('Any-Latin; Latin-ASCII');
        if ($transliterator !== null) {
            $folded = (string)$transliterator->transliterate($folded);
        }
        $tokens = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $folded) ?: [] as $token) {
            if ($token === '' || (mb_strlen($token) < 2 && !ctype_digit($token))) {
                continue;
            }
            $tokens[] = mb_substr($token, 0, self::MAX_TOKEN_CHARACTERS);
        }
        return $tokens;
    }

    /** A term's id: 31 bits of its hash (the engine takes unsigned 32-bit indices) */
    public static function findTermId(string $token): int
    {
        return crc32($token) & 0x7FFFFFFF;
    }
}
