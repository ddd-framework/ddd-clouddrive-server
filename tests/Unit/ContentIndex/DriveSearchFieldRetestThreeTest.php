<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchService;
use PHPUnit\Framework\TestCase;

/** Field retest of 3.12.0: a translation that is the query spelt right, the order inside a class, the joined text */
class DriveSearchFieldRetestThreeTest extends TestCase
{
    public function testATranslationThatIsTheQuerySpeltRightIsACorrection(): void
    {
        $this->assertSame('lernkarten', DriveSearchService::findSpellingOfTranslatedTerms('lernkartne', ['lernkarten', 'flashcards']));
        $this->assertSame('lernkarten', DriveSearchService::findSpellingOfTranslatedTerms('lernkraten', ['flashcards', 'lernkarten']));
        $this->assertNull(DriveSearchService::findSpellingOfTranslatedTerms('zahn', ['tooth', 'teeth']), 'a real translation');
        $this->assertNull(DriveSearchService::findSpellingOfTranslatedTerms('auge', ['eye', 'eyes']));
        $this->assertNull(DriveSearchService::findSpellingOfTranslatedTerms('e-bike leasing', ['E-Bike-Leasing']), 'the query itself');
        $this->assertNull(DriveSearchService::findSpellingOfTranslatedTerms('hand', ['hund']), 'four letters: short words lie one edit apart by chance');
    }

    public function testInsideAClassFactsComeBeforePassagesAndCodePassagesLast(): void
    {
        $this->assertSame(0, DriveContentSearchService::findMatchedPartOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_DESCRIPTION, null)));
        $this->assertSame(0, DriveContentSearchService::findMatchedPartOrder($this->buildCandidate(null, null)), 'found by its name');
        $this->assertSame(1, DriveContentSearchService::findMatchedPartOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_PASSAGE, DriveFileFamily::FAMILY_TEXT)));
        $this->assertSame(2, DriveContentSearchService::findMatchedPartOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_PASSAGE, DriveFileFamily::FAMILY_CODE)));
    }

    public function testTheJoinedTextIsKeptWhileThePagesAreUnchanged(): void
    {
        $driveDocumentText = new DriveDocumentText();
        $driveDocumentText->pageTexts = ["first line\nsecond line", "page two\nline two\nline three"];
        $this->assertSame(2, $driveDocumentText->findLineOfOffset(mb_strlen("first line\nsec")));
        $this->assertSame(3, $driveDocumentText->findLineOfOffset(mb_strlen("first line\nsecond line\fpage two\nline two\nli")), 'lines count from the page');
        $this->assertNull($driveDocumentText->findLineOfOffset(10_000));
        $driveDocumentText->pageTexts = ['changed'];
        $this->assertSame('changed', $driveDocumentText->getJoinedText(), 'new pages: joined again');
    }

    public function testALiteralHitOnlyInCodeOrMarkupRanksAfterTranslationHits(): void
    {
        $translatedOrder = DriveContentSearchService::findRankClassOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_DESCRIPTION, DriveFileFamily::FAMILY_IMAGE, null, DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS));
        $this->assertGreaterThan($translatedOrder, DriveContentSearchService::findRankClassOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_PASSAGE, DriveFileFamily::FAMILY_CODE, 'html')), 'source.html');
        $this->assertGreaterThan($translatedOrder, DriveContentSearchService::findRankClassOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_PASSAGE, DriveFileFamily::FAMILY_TEXT, 'md')), 'page.md');
        $descriptionOrder = DriveContentSearchService::findRankClassOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_DESCRIPTION, null, null, DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS));
        $this->assertLessThan($descriptionOrder, DriveContentSearchService::findRankClassOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_PASSAGE, DriveFileFamily::FAMILY_CODE, 'html')), 'still before the description-word class');
        $this->assertLessThan($translatedOrder, DriveContentSearchService::findRankClassOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_PASSAGE, DriveFileFamily::FAMILY_PDF, 'pdf')), 'a normal document keeps its place');
        $this->assertLessThan($translatedOrder, DriveContentSearchService::findRankClassOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_PASSAGE, DriveFileFamily::FAMILY_TEXT, 'txt')), 'plain text too');
        $this->assertLessThan($translatedOrder, DriveContentSearchService::findRankClassOrder($this->buildCandidate(DriveContentSearchHit::MATCHED_PART_DESCRIPTION, DriveFileFamily::FAMILY_CODE, 'html')), 'a code file found by its facts too');
    }

    protected function buildCandidate(?string $matchedPart, ?string $family, ?string $extension = null, string $rankClass = DriveContentSearchHit::RANK_CLASS_ALL_WORDS): DriveContentSearchCandidate
    {
        $driveContentSearchHit = new DriveContentSearchHit();
        $driveContentSearchHit->driveNodeId = 1;
        $driveContentSearchHit->rankClass = $rankClass;
        $driveContentSearchHit->matchedPart = $matchedPart;
        $driveIndexHit = null;
        if ($matchedPart !== null) {
            $driveIndexHit = new DriveIndexHit();
            $driveIndexHit->payload = DriveIndexPointPayload::fromEnginePayload(['tenantId' => 't', 'driveNodeId' => 1, 'driveSpaceId' => 1, 'kind' => $matchedPart === DriveContentSearchHit::MATCHED_PART_PASSAGE ? 'CONTENT' : 'FACTS', 'family' => $family, 'extension' => $extension]);
        }
        return DriveContentSearchCandidate::create($driveContentSearchHit, $driveIndexHit, 1.0);
    }
}
