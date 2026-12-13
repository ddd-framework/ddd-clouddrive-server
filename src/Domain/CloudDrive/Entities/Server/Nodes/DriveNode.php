<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\CloudDrive\Entities\Server\DriveServerEntityTrait;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode as ClientDriveNode;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNode;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;

/**
 * The server's binding of {@see ClientDriveNode} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveNode::newInstance()`, sets and relations give this class;
 * server code never uses `new`.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveSpaceId', 'parentNodeId', 'nameSlot'], nullsNotDistinct: true)]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'nameFolded'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'trashedAt'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'expiresAt'])]
// the uploader filter of file lists and C18 (the creators of a space): server-only, the drive's tables live here
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'createdByPrincipalKey'])]
// the name search (`LIKE '%word%'` on DRIVE_FOLDED_NAME(nameFolded)): Core's NAME fulltext index, on PostgreSQL a trigram
// GIN index over `ddd_fold(nameFolded) COLLATE "C"`, the expression of the search's predicate
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_FULLTEXT, indexColumns: ['nameFolded'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveNode::class)]
class DriveNode extends ClientDriveNode
{
    use DriveServerEntityTrait;

    /** @var string|null Who created the node (principal key) */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $createdByPrincipalKey = null;

    /** @var string|null Who trashed the node (principal key) */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $trashedByPrincipalKey = null;

    /** @var int|null The PREPARED transfer that holds this node until its finalize (docs/api.md 4.3: 409 NODE_LOCKED_BY_TRANSFER) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $lockedByDriveTransferId = null;

    /**
     * @var int|null The newest version's width in pixels, from its blob ({@see \DDD\Domain\CloudDrive\Entities\Server\Blobs\DriveBlob::$imageWidth});
     *     declared here as well until the server requires a client that carries it
     */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $imageWidth = null;

    /** @var int|null The newest version's height in pixels, from its blob */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $imageHeight = null;

    /** @var string|null The AI mark of the newest version's bytes (`AIImageKind::GENERATED` or `EDITED`), from its blob; null = none found or not read */
    #[Choice(choices: AIImageKind::ALL_KINDS)]
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $aiImageKind = null;

    #[DatabaseColumn(ignoreProperty: true)]
    #[HideProperty]
    #[Ignore]
    public ?int $createdByAccountId = null;

    #[DatabaseColumn(ignoreProperty: true)]
    #[HideProperty]
    #[Ignore]
    public ?int $trashedByAccountId = null;

    public function isLockedByTransfer(): bool
    {
        return ($this->lockedByDriveTransferId ?? null) !== null;
    }

    /**
     * @var string Characters a new or changed name never takes (the drive service's docs/api.md 4.14, reason code
     *     `NAME_UNSAFE_CHARACTERS`): C0 and C1 controls and DEL, the text-direction controls (U+200E, U+200F, U+061C,
     *     U+202A–U+202E, U+2066–U+2069), the line and paragraph separators (U+2028, U+2029), the invisible characters
     *     (U+200B, U+2060, U+FEFF, U+180E) and the tag characters (U+E0000–U+E007F, invisible ASCII for a model). They
     *     make `Invoice<U+202E>fdp.exe` show as `Invoiceexe.pdf`. Allowed: the joiners U+200C and U+200D (Persian and
     *     Indic names, emoji sequences) and the emoji variation selectors U+FE0E and U+FE0F. The drive service and its
     *     client keep this list and the two functions that use it byte-identical.
     */
    public const string UNSAFE_NAME_CHARACTERS_PATTERN = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{180E}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    /** @var string A name of nothing but the joiners U+200C / U+200D and whitespace (one joiner at least): it shows blank */
    public const string JOINERS_ONLY_NAME_PATTERN = '/^[\x{200C}\x{200D}\s\p{Z}]*[\x{200C}\x{200D}][\x{200C}\x{200D}\s\p{Z}]*$/u';

    /**
     * @var string Characters {@see escapeUnsafeNameCharacters()} writes visibly as `<U+200D>`: those of
     *     {@see UNSAFE_NAME_CHARACTERS_PATTERN} and the joiners U+200C and U+200D. The joiners are allowed in a name but
     *     stay escaped, so a line of a name stored with one reads, and hashes, as before the joiners were allowed.
     */
    public const string ESCAPED_NAME_CHARACTERS_PATTERN = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{180E}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    /**
     * Why a new or changed name is refused for its characters ({@see UNSAFE_NAME_CHARACTERS_PATTERN}, or a name of
     * joiners and whitespace only, {@see JOINERS_ONLY_NAME_PATTERN}), the name and the characters shown as `<U+202E>`;
     * null when it holds none. A name that is no valid UTF-8 is refused as well. A stored name that holds such a
     * character stays usable; only a name the caller gives meets this rule.
     */
    public static function findUnsafeNameCharactersReason(string $name): ?string
    {
        $matchResult = preg_match_all(static::UNSAFE_NAME_CHARACTERS_PATTERN, $name, $unsafeCharacterMatches);
        if ($matchResult === false) {
            return 'a name must be valid UTF-8';
        }
        if ($matchResult === 0) {
            if (preg_match(static::JOINERS_ONLY_NAME_PATTERN, $name) === 1) {
                return sprintf('"%s": a name cannot consist of joiners (U+200C, U+200D) and blanks only', static::escapeUnsafeNameCharacters($name));
            }
            return null;
        }
        $unsafeCharacters = array_values(array_unique($unsafeCharacterMatches[0]));
        return sprintf(
            '"%s": a name cannot contain control, text-direction or invisible characters (%s)',
            static::escapeUnsafeNameCharacters($name),
            implode(', ', array_map(static fn (string $unsafeCharacter): string => sprintf('U+%04X', mb_ord($unsafeCharacter, 'UTF-8')), $unsafeCharacters))
        );
    }

    /**
     * The text with every character of {@see ESCAPED_NAME_CHARACTERS_PATTERN} (the refused ones and the joiners)
     * written visibly as `<U+202E>`, for lines people read (consent cards, refusals): a stored name never renders
     * invisibly or reversed there
     */
    public static function escapeUnsafeNameCharacters(string $text): string
    {
        $escapedText = preg_replace_callback(
            static::ESCAPED_NAME_CHARACTERS_PATTERN,
            static fn (array $characterMatch): string => sprintf('<U+%04X>', mb_ord($characterMatch[0], 'UTF-8')),
            $text
        );
        return is_string($escapedText) ? $escapedText : (string)mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
}
