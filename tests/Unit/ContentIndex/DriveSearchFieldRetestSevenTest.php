<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchRun;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPassage;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchService;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use PHPUnit\Framework\TestCase;

/**
 * Field retest of 3.15.0: further matches come from the stored text the passage was cut from (no index query), and a
 * word its translations found close by meaning gets no spelling offer ("zahn" -> "zahl")
 */
class DriveSearchFieldRetestSevenTest extends TestCase
{
    public function testTheTokenPatternFindsWordsWithAccentsAndCase(): void
    {
        $pattern = (string)DriveContentSearchService::buildFoldedTokensPattern(['fruhling', 'strasse', 'aktion']);
        $this->assertSame(1, preg_match($pattern, 'Im FRÜHLING gibt es'));
        $this->assertSame(1, preg_match($pattern, 'die Straße hinunter'));
        $this->assertSame(0, preg_match($pattern, 'Frühjahrsaktionen'), 'a compound holding it inside: no (the index does not hold it as a word either)');
        $this->assertSame(1, preg_match($pattern, 'Aktionen im Mai'), 'a word starting with the token');
        $this->assertNull(DriveContentSearchService::buildFoldedTokensPattern(['', '-']));
    }

    public function testTheFurtherMatchesAreOtherPlacesOfTheWordsOtherPagesFirst(): void
    {
        $driveDocumentText = new DriveDocumentText();
        $driveDocumentText->state = DriveDocumentText::STATE_READY;
        $filler = str_repeat('Lorem ipsum dolor sit amet. ', 40);
        $driveDocumentText->pageTexts = ['Water the beds. ' . $filler . 'Water again at noon.', 'The water pump of the garden.', $filler . 'No word here.', 'Rain water tank.'];
        $shownLength = mb_strlen('Water the beds. ');
        $furtherMatches = DriveContentSearchService::findFurtherMatchesInText($driveDocumentText, ['water'], 0, $shownLength, 3, 'Water the beds.', DriveFileFamily::FAMILY_PDF);
        $pages = array_map(static fn (DriveSearchPassage $driveSearchPassage): ?int => $driveSearchPassage->page, array_values($furtherMatches->getElements()));
        $this->assertSame([2, 4, 1], $pages, 'pages 2 and 4 first, then the second place on the shown page');
        $this->assertStringContainsString('water pump', array_values($furtherMatches->getElements())[0]->passage);
        $this->assertNotEmpty(array_values($furtherMatches->getElements())[0]->highlights->getElements());
        $this->assertSame(0, DriveContentSearchService::findFurtherMatchesInText($driveDocumentText, ['pump'], 0, $shownLength, 0)->count(), 'off');
    }

    public function testThePageOfAPlace(): void
    {
        $driveDocumentText = new DriveDocumentText();
        $driveDocumentText->pageTexts = ['abc', 'défg', 'h'];
        $this->assertSame(1, $driveDocumentText->findPageOfOffset(0));
        $this->assertSame(1, $driveDocumentText->findPageOfOffset(3), 'the separator after page 1');
        $this->assertSame(2, $driveDocumentText->findPageOfOffset(4));
        $this->assertSame(3, $driveDocumentText->findPageOfOffset(9));
        $this->assertNull($driveDocumentText->findPageOfOffset(10));
        $this->assertNull($driveDocumentText->findPageOfOffset(-1));
        $this->assertSame([0, 3], [$driveDocumentText->findPageStartOffset(1), $driveDocumentText->findPageEndOffset(1)]);
        $this->assertSame([4, 8], [$driveDocumentText->findPageStartOffset(2), $driveDocumentText->findPageEndOffset(2)]);
        $this->assertSame([9, 10], [$driveDocumentText->findPageStartOffset(3), $driveDocumentText->findPageEndOffset(3)]);
        $this->assertNull($driveDocumentText->findPageStartOffset(4));
    }

    public function testATranslationHitAsCloseAsTheFloorMakesTheQueryAWord(): void
    {
        $driveContentSearchRun = new DriveContentSearchRun();
        $driveContentSearchRun->candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, 0.60, false], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.52, false]]);
        $this->assertTrue($driveContentSearchRun->hasStrongTranslationHitsAboveCut(0.48), '"zahn": tooth pictures at 0.60');
        $driveContentSearchRun->candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, 0.41, false]]);
        $this->assertFalse($driveContentSearchRun->hasStrongTranslationHitsAboveCut(0.48), 'weak: a typo the model guessed at');
        $driveContentSearchRun->candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, 0.60, true], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.70, false]]);
        $this->assertFalse($driveContentSearchRun->hasStrongTranslationHitsAboveCut(0.48), 'below the cut, or a meaning hit');
        $driveContentSearchRun->candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, null, false]]);
        $this->assertTrue($driveContentSearchRun->hasStrongTranslationHitsAboveCut(0.0), 'threshold 0 (default): any translation hit above the cut, it holds the term as whole words');
        $this->assertFalse($driveContentSearchRun->hasStrongTranslationHitsAboveCut(0.48), 'no similarity: not known to be close');
        $driveContentSearchRun->candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, 0.4922, false]]);
        $this->assertTrue($driveContentSearchRun->hasStrongTranslationHitsAboveCut(0.0), '"zahn" in the field: 0.4922');
    }

    /** @param array<int, array{0: string, 1: float|null, 2: bool}> $rows (method-local test rows) */
    protected function buildCandidates(array $rows): DriveContentSearchCandidates
    {
        $candidates = [];
        foreach ($rows as $index => [$rankClass, $meaningSimilarity, $isBelowCut]) {
            $driveContentSearchHit = new DriveContentSearchHit();
            $driveContentSearchHit->driveNodeId = $index + 1;
            $driveContentSearchHit->rankClass = $rankClass;
            $driveContentSearchHit->meaningSimilarity = $meaningSimilarity;
            $driveContentSearchHit->isBelowCut = $isBelowCut;
            $candidates[] = DriveContentSearchCandidate::create($driveContentSearchHit, null, 1.0);
        }
        return DriveContentSearchCandidates::fromCandidates($candidates);
    }

    public function testAWordHitOnAPictureShowsTheCaptionSentenceWithTheWordNeverTheFactsLine(): void
    {
        $listItem = new \stdClass();
        $listItem->description = 'AI image (generate) · model image-1 · 1024×1024';
        $listItem->tags = [];
        $driveContentSearchHit = new DriveContentSearchHit();
        $driveContentSearchHit->matchedPart = DriveContentSearchHit::MATCHED_PART_DESCRIPTION;
        $driveContentSearchHit->rankClass = DriveContentSearchHit::RANK_CLASS_ALL_WORDS;
        $driveContentSearchHit->captionText = 'A portrait in soft light. A close-up of a human eye with a blue iris.';
        $this->assertSame('A close-up of a human eye with a blue iris.', DriveSearchService::buildDescriptionMatchLine($driveContentSearchHit, $listItem, ['eye']));
        $this->assertNull(DriveSearchService::buildDescriptionMatchLine($driveContentSearchHit, $listItem, ['portrait-2024']), 'only the name matched: no line');
        $driveContentSearchHit->rankClass = DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS;
        $driveContentSearchHit->translatedTerm = 'iris';
        $this->assertSame('A close-up of a human eye with a blue iris.', DriveSearchService::buildDescriptionMatchLine($driveContentSearchHit, $listItem, ['regenbogenhaut']), 'a translation hit: the sentence with the translated term');
        $driveContentSearchHit->rankClass = DriveContentSearchHit::RANK_CLASS_MEANING;
        $this->assertSame($driveContentSearchHit->captionText, DriveSearchService::buildDescriptionMatchLine($driveContentSearchHit, $listItem, ['augen']), 'by meaning: the caption before the description');
    }

    public function testAMeaningHitIsOrderedByItsSimilarityWhereverItMatched(): void
    {
        $driveContentSearchCandidates = new DriveContentSearchCandidates();
        foreach ([[1, 0.34, DriveContentSearchHit::MATCHED_PART_DESCRIPTION], [2, 0.43, DriveContentSearchHit::MATCHED_PART_PASSAGE], [3, 0.39, DriveContentSearchHit::MATCHED_PART_PASSAGE]] as [$driveNodeId, $similarity, $matchedPart]) {
            $driveContentSearchHit = new DriveContentSearchHit();
            $driveContentSearchHit->driveNodeId = $driveNodeId;
            $driveContentSearchHit->rankClass = DriveContentSearchHit::RANK_CLASS_MEANING;
            $driveContentSearchHit->meaningSimilarity = $similarity;
            $driveContentSearchHit->matchedPart = $matchedPart;
            $driveContentSearchHit->isBelowCut = true;
            $driveIndexHit = new DriveIndexHit();
            $driveIndexHit->payload->kind = $matchedPart === DriveContentSearchHit::MATCHED_PART_PASSAGE ? DriveIndexPointPayload::KIND_CONTENT : DriveIndexPointPayload::KIND_FACTS;
            $driveContentSearchCandidates->add(DriveContentSearchCandidate::create($driveContentSearchHit, $driveIndexHit, 0.0));
        }
        // the fused order puts the file at 0.34 first (its name held a word), as below the cut on 3.15.1
        DriveContentSearchService::sortRankedCandidates($driveContentSearchCandidates, [1 => 0, 3 => 1, 2 => 2]);
        $this->assertSame([2, 3, 1], array_map(static fn (DriveContentSearchCandidate $driveContentSearchCandidate): int => $driveContentSearchCandidate->hit->driveNodeId, array_values($driveContentSearchCandidates->getElements())));
    }
}
