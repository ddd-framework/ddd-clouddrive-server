<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * `contentIndex.ocr` of the active tenant: whether the pages of a PDF without a text layer (a scan) are read by
 * tesseract for the content index, in which languages, and the caps that bound its CPU time per document (pages,
 * seconds per page, seconds per document, resolution of the drawn page). Runs only in the `drive_derive` consumer,
 * in the converter sandbox in multi-tenant mode.
 */
class DriveOcrSettings extends ValueObject
{
    /** tesseract's name of a language (traineddata file): `deu`, `eng`, `chi_sim`, `deu_latf` */
    public const string LANGUAGE_PATTERN = '/^[a-z]{3}(_[a-z]{2,8})?$/';

    public const array DEFAULT_LANGUAGES = ['deu', 'eng'];

    public const int DEFAULT_MAX_PAGES = 20;

    public const int DEFAULT_RESOLUTION_DPI = 200;

    public const int DEFAULT_PAGE_TIMEOUT_SECONDS = 60;

    public const int DEFAULT_MAX_DOCUMENT_SECONDS = 300;

    /** A page whose text layer has fewer non-blank characters than this is read by OCR */
    public const int DEFAULT_MIN_TEXT_LAYER_CHARACTERS = 20;

    /** Languages at most (each one costs tesseract time on every page) */
    public const int MAX_LANGUAGES = 4;

    public bool $isEnabled = true;

    /** @var string[] tesseract languages (`-l deu+eng`); only names of {@see LANGUAGE_PATTERN} */
    public array $languages = self::DEFAULT_LANGUAGES;

    /** @var int Pages of one document read by OCR at most (the first pages without a text layer) */
    public int $maxPages = self::DEFAULT_MAX_PAGES;

    /** @var int The resolution a page is drawn at for tesseract (pdftoppm `-r`) */
    public int $resolutionDpi = self::DEFAULT_RESOLUTION_DPI;

    /** @var int Seconds drawing and reading one page may take each */
    public int $pageTimeoutSeconds = self::DEFAULT_PAGE_TIMEOUT_SECONDS;

    /** @var int Seconds the OCR of one document may take in all; past it the pages read so far are kept */
    public int $maxDocumentSeconds = self::DEFAULT_MAX_DOCUMENT_SECONDS;

    public int $minTextLayerCharacters = self::DEFAULT_MIN_TEXT_LAYER_CHARACTERS;

    /** @param array<string, mixed> $ocrConfig the `contentIndex.ocr` block (internal configuration array) */
    public static function fromArray(array $ocrConfig): static
    {
        $driveOcrSettings = new static();
        $driveOcrSettings->isEnabled = ($ocrConfig['enabled'] ?? true) === true;
        $driveOcrSettings->languages = static::filterLanguages(is_array($ocrConfig['languages'] ?? null) ? $ocrConfig['languages'] : self::DEFAULT_LANGUAGES);
        $driveOcrSettings->maxPages = max(0, (int)($ocrConfig['maxPages'] ?? self::DEFAULT_MAX_PAGES));
        $driveOcrSettings->resolutionDpi = max(72, min(400, (int)($ocrConfig['resolutionDpi'] ?? self::DEFAULT_RESOLUTION_DPI)));
        $driveOcrSettings->pageTimeoutSeconds = max(1, (int)($ocrConfig['pageTimeoutSeconds'] ?? self::DEFAULT_PAGE_TIMEOUT_SECONDS));
        $driveOcrSettings->maxDocumentSeconds = max(1, (int)($ocrConfig['maxDocumentSeconds'] ?? self::DEFAULT_MAX_DOCUMENT_SECONDS));
        $driveOcrSettings->minTextLayerCharacters = max(1, (int)($ocrConfig['minTextLayerCharacters'] ?? self::DEFAULT_MIN_TEXT_LAYER_CHARACTERS));
        return $driveOcrSettings;
    }

    /**
     * The languages of a setting that are tesseract names (anything else is dropped: a value of a tenant file never
     * becomes an argument it does not look like), at most {@see MAX_LANGUAGES}, without repeats
     *
     * @param array<mixed> $configuredLanguages
     * @return string[]
     */
    public static function filterLanguages(array $configuredLanguages): array
    {
        $languages = [];
        foreach ($configuredLanguages as $configuredLanguage) {
            if (is_string($configuredLanguage) && preg_match(self::LANGUAGE_PATTERN, $configuredLanguage) === 1 && !in_array($configuredLanguage, $languages, true)) {
                $languages[] = $configuredLanguage;
            }
        }
        return array_slice($languages, 0, self::MAX_LANGUAGES);
    }

    /** Whether OCR runs at all: switched on and allowed at least one page */
    public function isActive(): bool
    {
        return $this->isEnabled && $this->maxPages > 0;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic('ocrSettings');
    }
}
