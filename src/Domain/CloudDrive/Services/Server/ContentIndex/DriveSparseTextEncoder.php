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

    public static function encode(string $text): DriveSparseVector
    {
        $termFrequencies = [];
        foreach (static::tokenize($text) as $token) {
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
