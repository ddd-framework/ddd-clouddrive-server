<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveBlobCaption;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveCaptionSettings;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;

/**
 * A machine caption is foreign text from a vision model: kept as valid UTF-8 without control, text-direction or
 * invisible characters, capped, with only well-formed language, model and input kind; it survives its stored JSON and
 * names the part a query matched.
 */
class DriveBlobCaptionTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testForeignValuesAreCleanedAndCapped(): void
    {
        $driveBlobCaption = DriveBlobCaption::sanitize(
            7,
            "A dog\u{202E}gnikrab\x07 on a   beach.\u{200B}\n" . str_repeat('x', 2000) . "\xC3\x28",
            ['dog', 'Dog', '', "beach\u{2066}", ...array_map(static fn(int $number): string => 'kw' . $number, range(1, 40))],
            "  Sale\u{0000} 50%  ",
            false,
            'de; DROP',
            'OPENAI.GPT6_LUNA',
            'preview'
        );

        $this->assertStringStartsWith('A dog gnikrab on a beach. x', $driveBlobCaption->text);
        $this->assertSame(DriveBlobCaption::MAX_TEXT_CHARACTERS, mb_strlen($driveBlobCaption->text));
        $this->assertSame(1, preg_match('//u', $driveBlobCaption->text), 'valid UTF-8');
        $this->assertSame(['dog', 'beach'], array_slice($driveBlobCaption->keywords, 0, 2), 'deduplicated case-folded, empty left out');
        $this->assertCount(DriveBlobCaption::MAX_KEYWORDS, $driveBlobCaption->keywords);
        $this->assertSame('Sale 50%', $driveBlobCaption->visibleText);
        $this->assertTrue($driveBlobCaption->containsText, 'visible text means the picture holds text');
        $this->assertNull($driveBlobCaption->languageCode, 'a malformed language is dropped');
        $this->assertSame('OPENAI.GPT6_LUNA', $driveBlobCaption->model);
        $this->assertSame(DriveBlobCaption::INPUT_KIND_PREVIEW, $driveBlobCaption->inputKind);
        $this->assertNull(DriveBlobCaption::sanitize(1, 'x', [], null, false, 'en', "model\nwith line", 'ORIGINAL')->model);
        $this->assertNull(DriveBlobCaption::sanitize(1, 'x', [], null, false, 'en', null, 'ORIGINAL')->inputKind);
    }

    public function testTheStoredJsonComesBackCleanedAgain(): void
    {
        $generatedAt = DateTime::fromString('2026-12-13 10:00:00');
        $driveBlobCaption = DriveBlobCaption::sanitize(9, 'Zwei Kinder spielen im Schnee.', ['children', 'snow'], null, false, 'de', 'TEST.MODEL', 'TILE', $generatedAt);

        $restored = DriveBlobCaption::fromStoredJson(9, $driveBlobCaption->toStoredJson());
        $this->assertSame($driveBlobCaption->text, $restored->text);
        $this->assertSame(['children', 'snow'], $restored->keywords);
        $this->assertSame('de', $restored->languageCode);
        $this->assertSame('2026-12-13 10:00:00', $restored->generatedAt->format('Y-m-d H:i:s'));
        $this->assertNull(DriveBlobCaption::fromStoredJson(9, '{broken'));
        $this->assertNull(DriveBlobCaption::fromStoredJson(9, null));
        $tampered = DriveBlobCaption::fromStoredJson(9, json_encode(['text' => "a\u{202E}b", 'keywords' => [['nested']], 'inputKind' => 'SVG']));
        $this->assertSame('a b', $tampered->text);
        $this->assertSame([], $tampered->keywords);
        $this->assertNull($tampered->inputKind);
    }

    public function testTheMatchTextIsThePartSharingTheMostQueryWords(): void
    {
        $driveBlobCaption = DriveBlobCaption::sanitize(3, 'Ein rotes Fahrrad am Zaun. Dahinter blühen Sonnenblumen.', ['bicycle', 'sunflower'], 'GARTEN 12', true, 'de', null, 'TILE');

        $this->assertSame('Dahinter blühen Sonnenblumen.', $driveBlobCaption->findMatchText('sonnenblumen blühen'));
        $this->assertSame('bicycle', $driveBlobCaption->findMatchText('Bicycle'));
        $this->assertSame('GARTEN 12', $driveBlobCaption->findMatchText('garten'));
        $this->assertSame('Ein rotes Fahrrad am Zaun.', $driveBlobCaption->findMatchText('velo'), 'a meaning hit shows the first sentence');
        $this->assertStringContainsString("GARTEN 12\nbicycle sunflower", $driveBlobCaption->buildFactsText());
        $this->assertFalse(DriveBlobCaption::sanitize(3, ' ', [], null, false, null, null, null)->hasText());
    }

    public function testCaptionsAreOnByDefaultAndATenantSwitchesThemOff(): void
    {
        $this->assertTrue(DriveCaptionSettings::fromConfig()->enabled);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.captions.enabled', false);
        $this->assertFalse(DriveCaptionSettings::fromConfig()->enabled);
    }
}
