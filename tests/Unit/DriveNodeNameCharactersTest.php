<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\Server\DriveArchivesService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The character rule of new and changed node names (docs/api.md 4.14): control, text-direction and invisible
 * characters are refused with NAME_UNSAFE_CHARACTERS and shown as `<U+XXXX>`; ZIP entries replace them with `_`
 */
class DriveNodeNameCharactersTest extends TestCase
{
    /** @return array<string, array{0: int}> */
    public static function provideUnsafeCodePoints(): array
    {
        $codePoints = [0x0000, 0x0009, 0x001F, 0x007F, 0x0080, 0x0085, 0x009F, 0x061C, 0x180E, 0x200B, 0x200C, 0x200D,
            0x200E, 0x200F, 0x202A, 0x202B, 0x202C, 0x202D, 0x202E, 0x2060, 0x2066, 0x2067, 0x2068, 0x2069, 0xFEFF];
        $cases = [];
        foreach ($codePoints as $codePoint) {
            $cases[sprintf('U+%04X', $codePoint)] = [$codePoint];
        }
        return $cases;
    }

    #[DataProvider('provideUnsafeCodePoints')]
    public function testEveryListedCharacterIsRefusedAndNamedVisibly(int $codePoint): void
    {
        $name = 'Invoice' . mb_chr($codePoint, 'UTF-8') . 'fdp.exe';
        $reason = DriveNode::findUnsafeNameCharactersReason($name);
        $codePointText = sprintf('U+%04X', $codePoint);
        self::assertNotNull($reason);
        self::assertStringContainsString('"Invoice<' . $codePointText . '>fdp.exe"', $reason);
        self::assertStringContainsString('(' . $codePointText . ')', $reason);
        self::assertSame(0, preg_match(DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN, $reason), 'the reason itself shows no unsafe character');
    }

    public function testOrdinaryNamesPass(): void
    {
        foreach (['Invoice.pdf', 'Rechnung März (2).pdf', 'عربي.txt', 'שלום.docx', '日本語 ファイル.xlsx', 'emoji 🎉.png', "it's a – dash.md", 'a' . str_repeat('b', 254)] as $name) {
            self::assertNull(DriveNode::findUnsafeNameCharactersReason($name), $name);
        }
    }

    public function testInvalidUtf8IsRefused(): void
    {
        self::assertSame('a name must be valid UTF-8', DriveNode::findUnsafeNameCharactersReason("bad\xC3\x28.txt"));
    }

    public function testSeveralCharactersAreNamedOnceEach(): void
    {
        $reason = (string)DriveNode::findUnsafeNameCharactersReason("a\u{202E}b\u{202E}c\u{200B}.txt");
        self::assertStringContainsString('(U+202E, U+200B)', $reason);
        self::assertStringContainsString('"a<U+202E>b<U+202E>c<U+200B>.txt"', $reason);
    }

    public function testEscapeLeavesOtherTextAlone(): void
    {
        self::assertSame('Rechnung <U+202E>fdp.exe – März', DriveNode::escapeUnsafeNameCharacters("Rechnung \u{202E}fdp.exe – März"));
        self::assertSame('plain', DriveNode::escapeUnsafeNameCharacters('plain'));
    }

    public function testTheServiceRuleThrowsWithItsCode(): void
    {
        DriveNodesService::requireNameWithoutUnsafeCharacters('clean name.txt');
        try {
            DriveNodesService::requireNameWithoutUnsafeCharacters("Invoice\u{202E}fdp.exe");
            self::fail('refused name passed');
        } catch (DriveServiceBadRequestException $refusal) {
            self::assertSame(DriveReasonCodes::NAME_UNSAFE_CHARACTERS, $refusal->reasonCode);
            self::assertStringContainsString('<U+202E>', $refusal->getMessage());
        }
    }

    public function testZipEntriesReplaceTheCharacters(): void
    {
        self::assertSame('Invoice_fdp.exe', DriveArchivesService::sanitizeName("Invoice\u{202E}fdp.exe"));
        self::assertSame('a_b_c', DriveArchivesService::sanitizeName("a\u{200B}b\u{0085}c"));
        self::assertSame('Rechnung März.pdf', DriveArchivesService::sanitizeName('Rechnung März.pdf'));
    }
}
