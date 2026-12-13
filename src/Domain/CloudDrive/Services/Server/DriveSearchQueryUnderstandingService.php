<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRecognizedFilter;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRecognizedFilters;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchDayWindow;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchQueryUnderstanding;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Reads filters out of a search query (`recognizeFilters`): type words (`pdf`, `bilder`, `tabelle`, `slides` …) and
 * wildcards (`*.pdf`) become kinds, time words (`heute`, `gestern`, `letzte woche`, `last 30 days` …) a change window
 * of whole days in the caller's time zone. The words are matched folded (case and accents do not matter) against the
 * built-in lists of the configured languages (`search.queryLanguages`, English always). A recognised filter the caller
 * declines (`declinedRecognizedFilters`, its key `filterName:value`) leaves its words in the query as text. The query is
 * foreign text: it is only compared with the lists, never interpreted otherwise.
 */
class DriveSearchQueryUnderstandingService extends Service
{
    public const string PERIOD_TODAY = 'TODAY';

    public const string PERIOD_YESTERDAY = 'YESTERDAY';

    public const string PERIOD_THIS_WEEK = 'THIS_WEEK';

    public const string PERIOD_LAST_WEEK = 'LAST_WEEK';

    public const string PERIOD_THIS_MONTH = 'THIS_MONTH';

    public const string PERIOD_LAST_MONTH = 'LAST_MONTH';

    public const string PERIOD_THIS_YEAR = 'THIS_YEAR';

    public const string PERIOD_LAST_YEAR = 'LAST_YEAR';

    /** The most words of one recognised phrase */
    public const int MAX_PHRASE_WORDS = 3;

    /** The most days of "last N days" */
    public const int MAX_RECENT_DAYS = 3660;

    /** @var string[] The languages of the built-in word lists */
    public const array LANGUAGES = ['de', 'en', 'fr', 'es', 'it', 'nl'];

    /** @var array<string, array<string, string>> Folded type words per language => kind */
    public const array TYPE_WORDS = [
        'en' => [
            'pdf' => 'PDF', 'pdfs' => 'PDF',
            'image' => 'IMAGE', 'images' => 'IMAGE', 'picture' => 'IMAGE', 'pictures' => 'IMAGE', 'photo' => 'IMAGE', 'photos' => 'IMAGE', 'pic' => 'IMAGE', 'pics' => 'IMAGE',
            'spreadsheet' => 'SPREADSHEET', 'spreadsheets' => 'SPREADSHEET', 'excel' => 'SPREADSHEET',
            'presentation' => 'PRESENTATION', 'presentations' => 'PRESENTATION', 'slides' => 'PRESENTATION', 'powerpoint' => 'PRESENTATION',
            'document' => 'DOCUMENT', 'documents' => 'DOCUMENT',
        ],
        'de' => [
            'bild' => 'IMAGE', 'bilder' => 'IMAGE', 'foto' => 'IMAGE', 'fotos' => 'IMAGE',
            'tabelle' => 'SPREADSHEET', 'tabellen' => 'SPREADSHEET',
            'prasentation' => 'PRESENTATION', 'prasentationen' => 'PRESENTATION', 'folien' => 'PRESENTATION',
            'dokument' => 'DOCUMENT', 'dokumente' => 'DOCUMENT',
        ],
        'fr' => [
            'photo' => 'IMAGE', 'photos' => 'IMAGE',
            'tableur' => 'SPREADSHEET',
            'presentation' => 'PRESENTATION', 'presentations' => 'PRESENTATION', 'diapositives' => 'PRESENTATION',
            'document' => 'DOCUMENT', 'documents' => 'DOCUMENT',
        ],
        'es' => [
            'imagen' => 'IMAGE', 'imagenes' => 'IMAGE', 'foto' => 'IMAGE', 'fotos' => 'IMAGE',
            'presentacion' => 'PRESENTATION', 'presentaciones' => 'PRESENTATION', 'diapositivas' => 'PRESENTATION',
            'documento' => 'DOCUMENT', 'documentos' => 'DOCUMENT',
        ],
        'it' => [
            'immagine' => 'IMAGE', 'immagini' => 'IMAGE', 'foto' => 'IMAGE',
            'presentazione' => 'PRESENTATION', 'presentazioni' => 'PRESENTATION',
            'documento' => 'DOCUMENT', 'documenti' => 'DOCUMENT',
        ],
        'nl' => [
            'afbeelding' => 'IMAGE', 'afbeeldingen' => 'IMAGE', 'foto' => 'IMAGE', 'fotos' => 'IMAGE',
            'presentatie' => 'PRESENTATION', 'presentaties' => 'PRESENTATION',
            'document' => 'DOCUMENT', 'documenten' => 'DOCUMENT',
        ],
    ];

    /** @var array<string, array<string, string>> Folded time phrases per language => period */
    public const array TIME_PHRASES = [
        'en' => [
            'today' => self::PERIOD_TODAY, 'yesterday' => self::PERIOD_YESTERDAY,
            'this week' => self::PERIOD_THIS_WEEK, 'last week' => self::PERIOD_LAST_WEEK,
            'this month' => self::PERIOD_THIS_MONTH, 'last month' => self::PERIOD_LAST_MONTH,
            'this year' => self::PERIOD_THIS_YEAR, 'last year' => self::PERIOD_LAST_YEAR,
        ],
        'de' => [
            'heute' => self::PERIOD_TODAY, 'gestern' => self::PERIOD_YESTERDAY,
            'diese woche' => self::PERIOD_THIS_WEEK, 'letzte woche' => self::PERIOD_LAST_WEEK, 'vorige woche' => self::PERIOD_LAST_WEEK, 'letzter woche' => self::PERIOD_LAST_WEEK,
            'diesen monat' => self::PERIOD_THIS_MONTH, 'dieser monat' => self::PERIOD_THIS_MONTH, 'letzten monat' => self::PERIOD_LAST_MONTH, 'letzter monat' => self::PERIOD_LAST_MONTH, 'vorigen monat' => self::PERIOD_LAST_MONTH,
            'dieses jahr' => self::PERIOD_THIS_YEAR, 'diesem jahr' => self::PERIOD_THIS_YEAR, 'letztes jahr' => self::PERIOD_LAST_YEAR, 'letzten jahr' => self::PERIOD_LAST_YEAR, 'voriges jahr' => self::PERIOD_LAST_YEAR,
        ],
        'fr' => [
            "aujourd'hui" => self::PERIOD_TODAY, 'hier' => self::PERIOD_YESTERDAY,
            'cette semaine' => self::PERIOD_THIS_WEEK, 'semaine derniere' => self::PERIOD_LAST_WEEK,
            'ce mois' => self::PERIOD_THIS_MONTH, 'mois dernier' => self::PERIOD_LAST_MONTH,
            'cette annee' => self::PERIOD_THIS_YEAR, 'annee derniere' => self::PERIOD_LAST_YEAR,
        ],
        'es' => [
            'hoy' => self::PERIOD_TODAY, 'ayer' => self::PERIOD_YESTERDAY,
            'esta semana' => self::PERIOD_THIS_WEEK, 'semana pasada' => self::PERIOD_LAST_WEEK,
            'este mes' => self::PERIOD_THIS_MONTH, 'mes pasado' => self::PERIOD_LAST_MONTH,
            'este ano' => self::PERIOD_THIS_YEAR, 'ano pasado' => self::PERIOD_LAST_YEAR,
        ],
        'it' => [
            'oggi' => self::PERIOD_TODAY, 'ieri' => self::PERIOD_YESTERDAY,
            'questa settimana' => self::PERIOD_THIS_WEEK, 'settimana scorsa' => self::PERIOD_LAST_WEEK,
            'questo mese' => self::PERIOD_THIS_MONTH, 'mese scorso' => self::PERIOD_LAST_MONTH,
            "quest'anno" => self::PERIOD_THIS_YEAR, 'anno scorso' => self::PERIOD_LAST_YEAR,
        ],
        'nl' => [
            'vandaag' => self::PERIOD_TODAY, 'gisteren' => self::PERIOD_YESTERDAY,
            'deze week' => self::PERIOD_THIS_WEEK, 'vorige week' => self::PERIOD_LAST_WEEK,
            'deze maand' => self::PERIOD_THIS_MONTH, 'vorige maand' => self::PERIOD_LAST_MONTH,
            'dit jaar' => self::PERIOD_THIS_YEAR, 'vorig jaar' => self::PERIOD_LAST_YEAR,
        ],
    ];

    /** @var array<string, string[]> Folded "last" words of "last N days" per language */
    public const array RECENT_DAYS_LAST_WORDS = [
        'en' => ['last', 'past'], 'de' => ['letzte', 'letzten', 'vergangene', 'vergangenen'], 'fr' => ['derniers'],
        'es' => ['ultimos'], 'it' => ['ultimi'], 'nl' => ['laatste', 'afgelopen'],
    ];

    /** @var array<string, string[]> Folded "days" words of "last N days" per language */
    public const array RECENT_DAYS_DAY_WORDS = [
        'en' => ['days'], 'de' => ['tage', 'tagen'], 'fr' => ['jours'], 'es' => ['dias'], 'it' => ['giorni'], 'nl' => ['dagen'],
    ];

    /** @var array<string, string> The kind of each family a wildcard may name (the others stay text) */
    public const array KINDS_BY_FAMILY = [
        DriveFileFamily::FAMILY_PDF => DriveSearchRequest::KIND_PDF,
        DriveFileFamily::FAMILY_IMAGE => DriveSearchRequest::KIND_IMAGE,
        DriveFileFamily::FAMILY_SPREADSHEET => DriveSearchRequest::KIND_SPREADSHEET,
        DriveFileFamily::FAMILY_PRESENTATION => DriveSearchRequest::KIND_PRESENTATION,
        DriveFileFamily::FAMILY_DOCUMENT => DriveSearchRequest::KIND_DOCUMENT,
        DriveFileFamily::FAMILY_TEXT => DriveSearchRequest::KIND_TEXT,
        DriveFileFamily::FAMILY_CODE => DriveSearchRequest::KIND_TEXT,
    ];

    /**
     * The filters of a query. Types are read only when `$recognizeTypes` (the request names no kinds itself), time
     * words only when `$recognizeTime` (the request names no change window). A word or phrase is taken once; a
     * declined filter (`$declinedKeys`, `filterName:value`) leaves its words as text.
     *
     * @param string[] $declinedKeys
     * @param string[] $languages the languages whose word lists apply (English always)
     */
    public function understandQuery(string $query, array $declinedKeys, array $languages, DateTimeZone $timeZone, int $nowTimestamp, bool $recognizeTypes = true, bool $recognizeTime = true): DriveSearchQueryUnderstanding
    {
        $driveSearchQueryUnderstanding = new DriveSearchQueryUnderstanding();
        $originalWords = array_values(array_filter(preg_split('/\s+/u', trim($query)) ?: [], static fn (string $word): bool => $word !== ''));
        $foldedWords = array_map(static fn (string $word): string => DriveNode::foldName($word), $originalWords);
        $languages = array_values(array_unique(['en', ...array_values(array_intersect(array_map('strtolower', $languages), static::LANGUAGES))]));
        $typeWords = [];
        $timePhrases = [];
        foreach ($languages as $language) {
            $typeWords += static::TYPE_WORDS[$language] ?? [];
            $timePhrases += static::TIME_PHRASES[$language] ?? [];
        }
        $declinedKeySet = array_flip($declinedKeys);
        $recognizedFilters = class_exists(DriveSearchRecognizedFilters::class) ? new DriveSearchRecognizedFilters() : null;
        $remainingWords = [];
        $wordIndex = 0;
        $wordCount = count($originalWords);
        while ($wordIndex < $wordCount) {
            $takenWordCount = 0;
            if ($recognizeTime && $driveSearchQueryUnderstanding->changedSince === null) {
                $driveSearchDayWindow = $this->findTimeWordsAt($foldedWords, $wordIndex, $timePhrases, $languages, $timeZone, $nowTimestamp);
                if ($driveSearchDayWindow !== null && !isset($declinedKeySet[DriveSearchRecognizedFilter::FILTER_CHANGED . ':' . $driveSearchDayWindow->buildFilterValue()])) {
                    $takenWordCount = $driveSearchDayWindow->wordCount;
                    $driveSearchQueryUnderstanding->changedSince = $driveSearchDayWindow->firstDay;
                    $driveSearchQueryUnderstanding->changedUntil = $driveSearchDayWindow->lastDay;
                    $this->addRecognizedFilter($recognizedFilters, DriveSearchRecognizedFilter::FILTER_CHANGED, $driveSearchDayWindow->buildFilterValue(), implode(' ', array_slice($originalWords, $wordIndex, $takenWordCount)), DriveSearchRecognizedFilter::RECOGNIZED_AS_TIME_WORD);
                }
            }
            if ($takenWordCount === 0 && $recognizeTypes) {
                $kind = $this->findKindOfWord($originalWords[$wordIndex], $foldedWords[$wordIndex], $typeWords);
                if ($kind !== null && !isset($declinedKeySet[DriveSearchRequest::FILTER_KINDS . ':' . $kind])) {
                    $takenWordCount = 1;
                    if (!in_array($kind, $driveSearchQueryUnderstanding->kinds, true)) {
                        $driveSearchQueryUnderstanding->kinds[] = $kind;
                    }
                    $recognizedAs = str_contains($originalWords[$wordIndex], '*') ? DriveSearchRecognizedFilter::RECOGNIZED_AS_WILDCARD : DriveSearchRecognizedFilter::RECOGNIZED_AS_TYPE_WORD;
                    $this->addRecognizedFilter($recognizedFilters, DriveSearchRequest::FILTER_KINDS, $kind, $originalWords[$wordIndex], $recognizedAs);
                }
            }
            if ($takenWordCount === 0) {
                // a wildcard that names no type stays as its text (`*` itself is no search word)
                $remainingWord = str_contains($originalWords[$wordIndex], '*') ? trim(str_replace('*', '', $originalWords[$wordIndex]), '.') : $originalWords[$wordIndex];
                if ($remainingWord !== '') {
                    $remainingWords[] = $remainingWord;
                }
                $takenWordCount = 1;
            }
            $wordIndex += $takenWordCount;
        }
        $driveSearchQueryUnderstanding->remainingQuery = implode(' ', $remainingWords);
        $driveSearchQueryUnderstanding->recognizedFilters = $recognizedFilters !== null && $recognizedFilters->count() > 0 ? $recognizedFilters : null;
        return $driveSearchQueryUnderstanding;
    }

    /**
     * The languages of a tenant's query words (`search.queryLanguages`, English always)
     *
     * @return string[]
     */
    public static function findConfiguredLanguages(): array
    {
        try {
            $languages = DriveServerSettings::get('settings.search.queryLanguages');
        } catch (Throwable) {
            $languages = null;
        }
        return array_values(array_unique(['en', ...(is_array($languages) ? array_map('strval', $languages) : ['de'])]));
    }

    /**
     * The kind a word names: a type word of the lists, or a wildcard `*.ext` / `*ext` whose extension names a family
     * of a kind; null for any other word
     *
     * @param array<string, string> $typeWords method-local lookup of folded type words
     */
    protected function findKindOfWord(string $originalWord, string $foldedWord, array $typeWords): ?string
    {
        if (str_contains($originalWord, '*')) {
            if (preg_match('/^\*\.?([a-z0-9]{1,10})$/', $foldedWord, $matches) !== 1) {
                return null;
            }
            return static::KINDS_BY_FAMILY[DriveFileFamily::findFamilyOfExtension($matches[1])] ?? null;
        }
        return $typeWords[$foldedWord] ?? null;
    }

    /**
     * The time phrase starting at a word (the longest of the lists, or "last N days") with its days; null when none
     * starts there
     *
     * @param string[] $foldedWords
     * @param array<string, string> $timePhrases method-local lookup of folded phrases
     * @param string[] $languages
     */
    protected function findTimeWordsAt(array $foldedWords, int $wordIndex, array $timePhrases, array $languages, DateTimeZone $timeZone, int $nowTimestamp): ?DriveSearchDayWindow
    {
        $today = (new DateTimeImmutable('@' . $nowTimestamp))->setTimezone($timeZone)->setTime(0, 0);
        for ($phraseWordCount = min(static::MAX_PHRASE_WORDS, count($foldedWords) - $wordIndex); $phraseWordCount >= 1; $phraseWordCount--) {
            $phrase = implode(' ', array_slice($foldedWords, $wordIndex, $phraseWordCount));
            if (isset($timePhrases[$phrase])) {
                $driveSearchDayWindow = static::findDayWindowOfPeriod($timePhrases[$phrase], $today);
                $driveSearchDayWindow->wordCount = $phraseWordCount;
                return $driveSearchDayWindow;
            }
            if ($phraseWordCount === 3) {
                $phraseWords = array_slice($foldedWords, $wordIndex, 3);
                foreach ($languages as $language) {
                    $lastWords = static::RECENT_DAYS_LAST_WORDS[$language] ?? [];
                    $dayWords = static::RECENT_DAYS_DAY_WORDS[$language] ?? [];
                    if (in_array($phraseWords[0], $lastWords, true) && ctype_digit($phraseWords[1]) && in_array($phraseWords[2], $dayWords, true)) {
                        $dayCount = max(1, min(static::MAX_RECENT_DAYS, (int)$phraseWords[1]));
                        return DriveSearchDayWindow::create($today->modify('-' . ($dayCount - 1) . ' days')->format('Y-m-d'), $today->format('Y-m-d'), 3);
                    }
                }
            }
        }
        return null;
    }

    /** The days of a period relative to today (weeks start on Monday) */
    public static function findDayWindowOfPeriod(string $period, DateTimeImmutable $today): DriveSearchDayWindow
    {
        $weekStart = $today->modify('-' . ((int)$today->format('N') - 1) . ' days');
        $year = (int)$today->format('Y');
        $days = match ($period) {
            self::PERIOD_YESTERDAY => [$today->modify('-1 day'), $today->modify('-1 day')],
            self::PERIOD_THIS_WEEK => [$weekStart, $today],
            self::PERIOD_LAST_WEEK => [$weekStart->modify('-7 days'), $weekStart->modify('-1 day')],
            self::PERIOD_THIS_MONTH => [$today->modify('first day of this month'), $today],
            self::PERIOD_LAST_MONTH => [$today->modify('first day of last month'), $today->modify('last day of last month')],
            self::PERIOD_THIS_YEAR => [$today->setDate($year, 1, 1), $today],
            self::PERIOD_LAST_YEAR => [$today->setDate($year - 1, 1, 1), $today->setDate($year - 1, 12, 31)],
            default => [$today, $today],
        };
        return DriveSearchDayWindow::create($days[0]->format('Y-m-d'), $days[1]->format('Y-m-d'));
    }

    protected function addRecognizedFilter(?DriveSearchRecognizedFilters $recognizedFilters, string $filterName, string $value, string $queryText, string $recognizedAs): void
    {
        if ($recognizedFilters === null) {
            return;
        }
        $driveSearchRecognizedFilter = DriveSearchRecognizedFilter::create($filterName, $value, $queryText, $recognizedAs);
        $recognizedFilters->add($driveSearchRecognizedFilter);
    }
}
