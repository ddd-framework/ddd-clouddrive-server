<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveFileFamily;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `DriveFileFamily::findFamily()`: between TEXT and CODE the extension decides, every other rule unchanged */
class DriveFileFamilyTest extends TestCase
{
    /**
     * Content type, file name, expected family. The SQL agreement test of the list filter
     * (`tests/Integration/FileFamilyAgreementTest`) runs the same rows.
     *
     * @var string[][]
     */
    public const array FAMILY_CASES = [
        // TEXT extension under a CODE type: the extension decides
        ['text/html', 'notes.md', DriveFileFamily::FAMILY_TEXT],
        ['text/html', 'notes (copy).md', DriveFileFamily::FAMILY_TEXT],
        ['text/html', 'note-renamed.txt', DriveFileFamily::FAMILY_TEXT],
        ['text/x-shellscript', 'install.txt', DriveFileFamily::FAMILY_TEXT],
        ['text/x-c', 'readme.md', DriveFileFamily::FAMILY_TEXT],
        ['application/json', 'data.txt', DriveFileFamily::FAMILY_TEXT],
        ['text/html; charset=utf-8', 'Notes.MD', DriveFileFamily::FAMILY_TEXT],
        ['application/xml', 'server.log', DriveFileFamily::FAMILY_TEXT],
        // CODE extension under a TEXT type
        ['text/plain', 'app.py', DriveFileFamily::FAMILY_CODE],
        ['text/plain', 'main.ts', DriveFileFamily::FAMILY_CODE],
        ['text/markdown', 'script.py', DriveFileFamily::FAMILY_CODE],
        ['text/plain', 'config.json', DriveFileFamily::FAMILY_CODE],
        ['text/html', 'page.html', DriveFileFamily::FAMILY_CODE],
        ['application/json', 'config.json', DriveFileFamily::FAMILY_CODE],
        ['text/x-c', 'main.c', DriveFileFamily::FAMILY_CODE],
        // CODE extension under another CODE type
        ['text/html', 'style.css', DriveFileFamily::FAMILY_CODE],
        // TEXT on both sides
        ['text/plain', 'notes.md', DriveFileFamily::FAMILY_TEXT],
        ['text/markdown', 'notes.md', DriveFileFamily::FAMILY_TEXT],
        // no extension (or none of a family): the type decides
        ['text/plain', 'README', DriveFileFamily::FAMILY_TEXT],
        ['text/html', 'README', DriveFileFamily::FAMILY_CODE],
        ['application/json', 'payload', DriveFileFamily::FAMILY_CODE],
        ['text/html', 'page.xyz', DriveFileFamily::FAMILY_CODE],
        ['text/markdown', 'notes.xyz', DriveFileFamily::FAMILY_TEXT],
        // a type of another family keeps it
        ['application/pdf', 'notes.md', DriveFileFamily::FAMILY_PDF],
        ['text/csv', 'notes.md', DriveFileFamily::FAMILY_SPREADSHEET],
        ['image/png', 'notes.txt', DriveFileFamily::FAMILY_IMAGE],
        ['image/svg+xml', 'icon.html', DriveFileFamily::FAMILY_VECTOR],
        ['application/zip', 'bundle.json', DriveFileFamily::FAMILY_ARCHIVE],
        // a textual type with an extension of another family: the type decides (unchanged)
        ['text/html', 'report.pdf', DriveFileFamily::FAMILY_CODE],
        ['text/markdown', 'photo.png', DriveFileFamily::FAMILY_TEXT],
        // weak type: an extension of any family decides
        ['text/plain', 'table.csv', DriveFileFamily::FAMILY_SPREADSHEET],
        ['text/plain', 'photo.png', DriveFileFamily::FAMILY_IMAGE],
        // a type that tells nothing: the extension decides
        ['application/octet-stream', 'notes.md', DriveFileFamily::FAMILY_TEXT],
        ['application/octet-stream', 'app.py', DriveFileFamily::FAMILY_CODE],
        ['', 'photo.png', DriveFileFamily::FAMILY_IMAGE],
        ['application/octet-stream', 'blob', DriveFileFamily::FAMILY_OTHER],
        // an unknown type: the extension decides, else OTHER
        ['application/x-unknown', 'notes.md', DriveFileFamily::FAMILY_TEXT],
        ['application/x-unknown', 'blob.xyz', DriveFileFamily::FAMILY_OTHER],
        ['audio/flac', 'x.flac', DriveFileFamily::FAMILY_AUDIO],
    ];

    /** @return iterable<string, string[]> */
    public static function provideFamilyCases(): iterable
    {
        foreach (self::FAMILY_CASES as [$contentType, $fileName, $expectedFamily]) {
            yield "{$fileName} as '{$contentType}'" => [$contentType, $fileName, $expectedFamily];
        }
    }

    #[DataProvider('provideFamilyCases')]
    public function testFindFamily(string $contentType, string $fileName, string $expectedFamily): void
    {
        $this->assertSame($expectedFamily, DriveFileFamily::findFamily($contentType, $fileName));
    }

    public function testNullContentTypeLetsTheExtensionDecide(): void
    {
        $this->assertSame(DriveFileFamily::FAMILY_TEXT, DriveFileFamily::findFamily(null, 'notes.md'));
        $this->assertSame(DriveFileFamily::FAMILY_OTHER, DriveFileFamily::findFamily(null, null));
    }

    public function testRenameChangesTheFamilyUnderTheStoredType(): void
    {
        $this->assertSame(DriveFileFamily::FAMILY_CODE, DriveFileFamily::findFamily('text/html', 'x.html'));
        $this->assertSame(DriveFileFamily::FAMILY_TEXT, DriveFileFamily::findFamily('text/html', 'x.txt'), 'renamed, the stored type kept');
    }

    public function testTextualListsCoverTextAndCode(): void
    {
        $this->assertSame([DriveFileFamily::FAMILY_TEXT, DriveFileFamily::FAMILY_CODE], DriveFileFamily::TEXTUAL_FAMILIES);
        $this->assertContains('md', DriveFileFamily::findTextualExtensions());
        $this->assertContains('py', DriveFileFamily::findTextualExtensions());
        $this->assertNotContains('csv', DriveFileFamily::findTextualExtensions());
        $this->assertContains('text/html', DriveFileFamily::findTextualContentTypes());
        $this->assertSame(['text/'], DriveFileFamily::findTextualContentTypePrefixes());
    }
}
