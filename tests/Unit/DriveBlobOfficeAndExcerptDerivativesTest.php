<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivativesBackfill;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use PHPUnit\Framework\TestCase;

/**
 * Previews of Office documents and text files ({@see DriveBlobDerivativesService}): which stored types are sources,
 * the format an Office type stands for, the excerpt of a text (bounded, plain, every control and text-direction
 * character visible), the kinds and variants of the job
 */
class DriveBlobOfficeAndExcerptDerivativesTest extends TestCase
{
    public function testTheSixOfficeFormatsAreSourcesTheLegacyOnesAreNot(): void
    {
        foreach (DriveBlobDerivativesService::OFFICE_SOURCE_CONTENT_TYPES as $officeContentType) {
            $this->assertTrue(DriveBlobDerivativesService::isOfficeSourceContentType($officeContentType), $officeContentType);
            $this->assertTrue(DriveBlobDerivativesService::isDerivativeSourceContentType($officeContentType), $officeContentType);
            $this->assertNotNull(DriveOfficeRenditionsService::findExtensionOfContentType($officeContentType), $officeContentType);
        }
        $this->assertSame('docx', DriveOfficeRenditionsService::findExtensionOfContentType('application/vnd.openxmlformats-officedocument.wordprocessingml.document; charset=binary'));
        $this->assertSame('odp', DriveOfficeRenditionsService::findExtensionOfContentType('application/vnd.oasis.opendocument.presentation'));
        foreach (['application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint', 'application/zip'] as $otherContentType) {
            $this->assertFalse(DriveBlobDerivativesService::isOfficeSourceContentType($otherContentType), $otherContentType);
            $this->assertNull(DriveOfficeRenditionsService::findExtensionOfContentType($otherContentType), $otherContentType);
        }
    }

    public function testPassiveTextTypesGetAnExcerptActiveOnesDoNot(): void
    {
        foreach (['text/plain', 'text/markdown', 'text/csv', 'text/x-php', 'text/x-python; charset=utf-8', 'application/json', 'application/yaml'] as $textContentType) {
            $this->assertTrue(DriveBlobDerivativesService::isExcerptSourceContentType($textContentType), $textContentType);
            $this->assertTrue(DriveBlobDerivativesService::isDerivativeSourceContentType($textContentType), $textContentType);
        }
        foreach (['text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/javascript', 'text/javascript', 'application/octet-stream', 'application/pdf'] as $otherContentType) {
            $this->assertFalse(DriveBlobDerivativesService::isExcerptSourceContentType($otherContentType), $otherContentType);
        }
    }

    public function testTheExcerptKeepsTheFirstLinesWithinItsBounds(): void
    {
        $text = "\r\n\r\n# Title\r\n\r\n\r\n\tindented line   \r\nthird\n" . implode("\n", array_map(static fn(int $lineNumber): string => 'line ' . $lineNumber, range(1, 30)));
        $excerpt = DriveBlobDerivativesService::buildExcerptOfText($text, 8, 600);
        $this->assertSame("# Title\n\n    indented line\nthird\nline 1\nline 2\nline 3\nline 4", $excerpt, 'leading blanks dropped, blank runs kept as one, tabs as spaces, trailing spaces cut');
        $this->assertCount(8, explode("\n", $excerpt));

        $longExcerpt = DriveBlobDerivativesService::buildExcerptOfText(str_repeat('abcdefghij', 200) . "\nnext", 8, 600);
        $this->assertSame(600, mb_strlen($longExcerpt), 'a long line is cut at the character bound');
        $this->assertStringNotContainsString('next', $longExcerpt);

        $this->assertSame('', DriveBlobDerivativesService::buildExcerptOfText(" \n\t\n\r\n"), 'no printable line');
        $this->assertSame('', DriveBlobDerivativesService::buildExcerptOfText(''));
    }

    public function testControlAndDirectionCharactersAreWrittenVisibly(): void
    {
        $excerpt = DriveBlobDerivativesService::buildExcerptOfText("Invoice\u{202E}fdp.exe\nbell\x07 and \u{200B}zero width\nesc\x1b[31mred\nkeep ä ö ü 😀");
        $this->assertSame("Invoice<U+202E>fdp.exe\nbell<U+0007> and <U+200B>zero width\nesc<U+001B>[31mred\nkeep ä ö ü 😀", $excerpt);
        $this->assertSame(0, preg_match('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $excerpt));
    }

    public function testMarkupStaysTextAndForeignEncodingsAreRead(): void
    {
        $this->assertSame('<script>alert(1)</script>', DriveBlobDerivativesService::buildExcerptOfText('<script>alert(1)</script>'), 'plain text: the reader escapes, the excerpt never interprets');
        $this->assertSame('Grüße', DriveBlobDerivativesService::buildExcerptOfText("Gr\xFC\xDFe"), 'Windows-1252 bytes read as text');
        $this->assertTrue(mb_check_encoding(DriveBlobDerivativesService::buildExcerptOfText("ab\xFF\xFEcd\x00ef"), 'UTF-8'));
    }

    public function testTheExcerptHasItsOwnKindAndVariant(): void
    {
        $this->assertSame(DriveBlobDerivative::VARIANT_TEXT, DriveBlobDerivative::findVariantOfKind(DriveBlobDerivative::KIND_EXCERPT));
        $this->assertSame(DriveBlobDerivative::VARIANT_WEBP, DriveBlobDerivative::findVariantOfKind(DriveBlobDerivative::KIND_TILE));
        $this->assertSame([DriveBlobDerivative::KIND_EXCERPT], DriveBlobDerivativesService::findKindsOfSourceFamily(DriveBlobDerivativesService::SOURCE_FAMILY_TEXT));
        $this->assertSame(DriveBlobDerivative::PICTURE_KINDS, DriveBlobDerivativesService::findKindsOfSourceFamily(DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE));
        $this->assertSame(DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE, DriveBlobDerivativesService::SOURCE_FAMILIES[array_key_last(DriveBlobDerivativesService::SOURCE_FAMILIES)], 'Office last');

        $excerptDerivative = new DriveBlobDerivative();
        $excerptDerivative->kind = DriveBlobDerivative::KIND_EXCERPT;
        $excerptDerivative->state = DriveBlobDerivative::STATE_READY;
        $excerptDerivative->placeholder = 'first line';
        $this->assertTrue($excerptDerivative->isExcerptReady());
        $this->assertFalse($excerptDerivative->isReady(), 'no stored object, no delivery');
    }

    public function testTheBackfillCountsBySourceFamily(): void
    {
        $driveBlobDerivativesBackfill = new DriveBlobDerivativesBackfill();
        $driveBlobDerivativesBackfill->addBlobsOfSourceFamily(DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE, [7, 8]);
        $driveBlobDerivativesBackfill->addBlobsOfSourceFamily(DriveBlobDerivativesService::SOURCE_FAMILY_TEXT, [9]);
        $this->assertSame(2, $driveBlobDerivativesBackfill->officeBlobs);
        $this->assertSame(1, $driveBlobDerivativesBackfill->countBlobsOfSourceFamily(DriveBlobDerivativesService::SOURCE_FAMILY_TEXT));
        $this->assertSame(3, $driveBlobDerivativesBackfill->countBlobs());
        $this->assertSame([7, 8, 9], $driveBlobDerivativesBackfill->driveBlobIds);
    }
}
