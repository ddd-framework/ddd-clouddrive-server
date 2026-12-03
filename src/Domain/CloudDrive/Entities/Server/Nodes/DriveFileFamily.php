<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily as ClientDriveFileFamily;

/**
 * {@see ClientDriveFileFamily} with the family CODE (source code, markup and configuration: `.php`, `.ts`, `.json`,
 * `.yaml`, `.html` …) split from TEXT (plain text, Markdown, logs), and OTHER as a family a filter accepts. The tables
 * are the ones the client carries from its next release on (pending client change); until the server requires that
 * release, the server answers and filters with this class. `findFamily()` and the SQL condition of
 * {@see \DDD\Domain\CloudDrive\Services\Server\DriveNodesService::buildFamilyCondition()} follow the same rules:
 *
 * 1. a type that tells nothing (`application/octet-stream`, none): the extension decides, else OTHER;
 * 2. a weak type (`text/plain`, {@see WEAK_CONTENT_TYPES}): an extension of a family decides (a `.py` or `.csv` sent as
 *    `text/plain`), else the type's own family (TEXT);
 * 3. between the textual families TEXT and CODE ({@see TEXTUAL_FAMILIES}) the extension decides: when the type names
 *    one of them (an exact type or a prefix) and the extension names one of them, the extension's family wins. An
 *    upload's sniffed type of a Markdown or plain text file is often a code type (`text/html`, `text/x-shellscript`,
 *    `text/x-c`, `application/json` …): `notes.md` stays TEXT, `app.py` sent as `text/markdown` is CODE;
 * 4. the exact types of every family, then the prefixes (`image/`, `video/`, `text/`);
 * 5. any other type: the extension decides, else OTHER.
 *
 * A type of another family keeps it (`notes.md` as `application/pdf` is PDF, `.md` as `text/csv` SPREADSHEET), and
 * without an extension of a family the type decides (`README` as `text/html` is CODE).
 */
class DriveFileFamily extends ClientDriveFileFamily
{
    public const string FAMILY_CODE = 'CODE';

    public const string FAMILY_AUDIO = 'AUDIO';

    /** @var string[] Every family, in the order a list sorted by kind shows them (OTHER last) */
    public const array FAMILIES = [
        self::FAMILY_PDF, self::FAMILY_SPREADSHEET, self::FAMILY_DOCUMENT, self::FAMILY_PRESENTATION, self::FAMILY_CODE,
        self::FAMILY_TEXT, self::FAMILY_IMAGE, self::FAMILY_VECTOR, self::FAMILY_VIDEO, self::FAMILY_AUDIO, self::FAMILY_ARCHIVE,
        self::FAMILY_OTHER,
    ];

    /** @var array<string, string[]> Exact content types per family (checked before the prefixes) */
    public const array CONTENT_TYPES_BY_FAMILY = [
        self::FAMILY_PDF => ['application/pdf'],
        self::FAMILY_SPREADSHEET => [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.ms-excel',
            'application/vnd.oasis.opendocument.spreadsheet', 'text/csv', 'text/tab-separated-values',
        ],
        self::FAMILY_DOCUMENT => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/msword',
            'application/vnd.oasis.opendocument.text', 'application/rtf', 'text/rtf',
        ],
        self::FAMILY_PRESENTATION => [
            'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/vnd.ms-powerpoint',
            'application/vnd.oasis.opendocument.presentation',
        ],
        self::FAMILY_VECTOR => ['image/svg+xml'],
        self::FAMILY_AUDIO => ['application/ogg'],
        self::FAMILY_ARCHIVE => [
            'application/zip', 'application/x-zip-compressed', 'application/gzip', 'application/x-tar',
            'application/x-7z-compressed', 'application/vnd.rar',
        ],
        self::FAMILY_CODE => [
            'application/json', 'application/ld+json', 'application/xml', 'text/xml', 'application/x-yaml', 'application/yaml',
            'text/yaml', 'text/x-yaml', 'application/toml', 'text/x-toml', 'text/html', 'application/xhtml+xml', 'text/css',
            'text/javascript', 'application/javascript', 'application/x-javascript', 'application/typescript',
            'text/x-typescript', 'application/x-php', 'text/x-php', 'application/x-httpd-php', 'text/x-python',
            'text/x-script.python', 'application/x-python-code', 'text/x-java', 'text/x-java-source', 'text/x-c',
            'text/x-csrc', 'text/x-chdr', 'text/x-c++', 'text/x-c++src', 'text/x-csharp', 'text/x-go', 'text/x-rust',
            'text/x-ruby', 'application/x-ruby', 'text/x-kotlin', 'text/x-swift', 'text/x-shellscript', 'application/x-sh',
            'application/x-shellscript', 'text/x-sh', 'application/sql', 'text/x-sql',
        ],
        self::FAMILY_TEXT => [],
    ];

    /** @var array<string, string[]> Content type prefixes per family (after the exact types of every family) */
    public const array CONTENT_TYPE_PREFIXES_BY_FAMILY = [
        self::FAMILY_IMAGE => ['image/'],
        self::FAMILY_VIDEO => ['video/'],
        self::FAMILY_AUDIO => ['audio/'],
        self::FAMILY_TEXT => ['text/'],
    ];

    /** @var array<string, string[]> Extensions per family (lower case, without the dot) */
    public const array EXTENSIONS_BY_FAMILY = [
        self::FAMILY_PDF => ['pdf'],
        self::FAMILY_SPREADSHEET => ['xlsx', 'xls', 'ods', 'csv', 'tsv'],
        self::FAMILY_DOCUMENT => ['docx', 'doc', 'odt', 'rtf'],
        self::FAMILY_PRESENTATION => ['pptx', 'ppt', 'odp'],
        self::FAMILY_CODE => [
            'json', 'xml', 'yaml', 'yml', 'toml', 'ini', 'html', 'htm', 'css', 'scss', 'sass', 'less', 'js', 'mjs', 'cjs',
            'jsx', 'ts', 'tsx', 'vue', 'svelte', 'php', 'py', 'rb', 'java', 'kt', 'kts', 'scala', 'groovy', 'gradle', 'go',
            'rs', 'c', 'h', 'cc', 'cpp', 'hpp', 'cs', 'swift', 'dart', 'lua', 'pl', 'r', 'sh', 'bash', 'zsh', 'ps1', 'bat',
            'sql', 'graphql',
        ],
        self::FAMILY_TEXT => ['txt', 'text', 'md', 'markdown', 'rst', 'log'],
        self::FAMILY_IMAGE => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'avif', 'bmp', 'tif', 'tiff'],
        self::FAMILY_VECTOR => ['svg'],
        self::FAMILY_VIDEO => ['mp4', 'mov', 'webm', 'm4v', 'avi', 'mkv'],
        self::FAMILY_AUDIO => ['mp3', 'm4a', 'wav', 'ogg', 'oga', 'flac', 'aac', 'opus', 'wma', 'aif', 'aiff', 'mid', 'midi', 'amr'],
        self::FAMILY_ARCHIVE => ['zip', 'gz', 'tgz', 'tar', '7z', 'rar'],
    ];

    /** @var string[] Types that say only "text": an extension of a family wins over them */
    public const array WEAK_CONTENT_TYPES = ['text/plain'];

    /** @var string[] The families read as text: between them the extension decides over the content type */
    public const array TEXTUAL_FAMILIES = [self::FAMILY_TEXT, self::FAMILY_CODE];

    /**
     * The family of a file by the rules of the class comment; OTHER when nothing tells.
     */
    public static function findFamily(?string $contentType, ?string $fileName = null): string
    {
        $normalizedContentType = static::normalizeContentType($contentType);
        $familyOfExtension = static::findFamilyOfExtension(static::findExtension((string)$fileName));
        if (in_array($normalizedContentType, static::UNSPECIFIC_CONTENT_TYPES, true)) {
            return $familyOfExtension;
        }
        if (in_array($normalizedContentType, static::WEAK_CONTENT_TYPES, true) && $familyOfExtension !== static::FAMILY_OTHER) {
            return $familyOfExtension;
        }
        $familyOfContentType = static::findFamilyOfContentType($normalizedContentType);
        if (
            $familyOfContentType !== null && in_array($familyOfContentType, static::TEXTUAL_FAMILIES, true)
            && in_array($familyOfExtension, static::TEXTUAL_FAMILIES, true)
        ) {
            return $familyOfExtension;
        }
        return $familyOfContentType ?? $familyOfExtension;
    }

    /** Lower case, without parameters (`text/plain; charset=utf-8` → `text/plain`) */
    public static function normalizeContentType(?string $contentType): string
    {
        return strtolower(trim(explode(';', (string)$contentType)[0]));
    }

    /** The family of a normalized content type by the exact types, then the prefixes; null when none names it */
    public static function findFamilyOfContentType(string $normalizedContentType): ?string
    {
        foreach (static::CONTENT_TYPES_BY_FAMILY as $family => $contentTypes) {
            if (in_array($normalizedContentType, $contentTypes, true)) {
                return $family;
            }
        }
        foreach (static::CONTENT_TYPE_PREFIXES_BY_FAMILY as $family => $contentTypePrefixes) {
            foreach ($contentTypePrefixes as $contentTypePrefix) {
                if (str_starts_with($normalizedContentType, $contentTypePrefix)) {
                    return $family;
                }
            }
        }
        return null;
    }

    /** The family of an extension (lower case, without the dot); OTHER for none or an unknown one */
    public static function findFamilyOfExtension(string $extension): string
    {
        if ($extension === '') {
            return static::FAMILY_OTHER;
        }
        foreach (static::EXTENSIONS_BY_FAMILY as $family => $extensions) {
            if (in_array($extension, $extensions, true)) {
                return $family;
            }
        }
        return static::FAMILY_OTHER;
    }

    /** @return string[] Every exact content type of every family */
    public static function findAllContentTypes(): array
    {
        return array_values(array_merge(...array_values(static::CONTENT_TYPES_BY_FAMILY)));
    }

    /** @return string[] Every content type prefix of every family */
    public static function findAllContentTypePrefixes(): array
    {
        return array_values(array_merge(...array_values(static::CONTENT_TYPE_PREFIXES_BY_FAMILY)));
    }

    /** @return string[] The exact content types of the textual families ({@see TEXTUAL_FAMILIES}) */
    public static function findTextualContentTypes(): array
    {
        $textualContentTypes = [];
        foreach (static::TEXTUAL_FAMILIES as $textualFamily) {
            array_push($textualContentTypes, ...(static::CONTENT_TYPES_BY_FAMILY[$textualFamily] ?? []));
        }
        return $textualContentTypes;
    }

    /** @return string[] The content type prefixes of the textual families ({@see TEXTUAL_FAMILIES}) */
    public static function findTextualContentTypePrefixes(): array
    {
        $textualContentTypePrefixes = [];
        foreach (static::TEXTUAL_FAMILIES as $textualFamily) {
            array_push($textualContentTypePrefixes, ...(static::CONTENT_TYPE_PREFIXES_BY_FAMILY[$textualFamily] ?? []));
        }
        return $textualContentTypePrefixes;
    }

    /** @return string[] The extensions of the textual families ({@see TEXTUAL_FAMILIES}) */
    public static function findTextualExtensions(): array
    {
        $textualExtensions = [];
        foreach (static::TEXTUAL_FAMILIES as $textualFamily) {
            array_push($textualExtensions, ...(static::EXTENSIONS_BY_FAMILY[$textualFamily] ?? []));
        }
        return $textualExtensions;
    }

    /** @return string[] Every extension of every family */
    public static function findAllExtensions(): array
    {
        return array_values(array_merge(...array_values(static::EXTENSIONS_BY_FAMILY)));
    }
}
