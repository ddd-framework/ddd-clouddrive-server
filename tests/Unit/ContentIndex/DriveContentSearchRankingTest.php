<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRanges;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveQdrantContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveSparseTextEncoder;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use PHPUnit\Framework\TestCase;

/**
 * The ranking of a content search: rank classes (exact name > name prefix > phrase > all words > meaning > some
 * words), the quality cut (relative to the best meaning hit and the best word coverage), the query's content words,
 * highlights in UTF-16 code units, passages cut at word boundaries and lines of a text without pages.
 */
class DriveContentSearchRankingTest extends TestCase
{
    public function testNameHitsRankByHowTheNameMatches(): void
    {
        $query = DriveNode::foldName('Lernkarten');
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_EXACT_NAME, DriveContentSearchService::findRankClass($this->buildNode('Lernkarten.pdf'), true, null, $query, 1, 0.0));
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_NAME_PREFIX, DriveContentSearchService::findRankClass($this->buildNode('Lernkarten Biologie.pdf'), true, null, $query, 1, 0.0));
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_ALL_WORDS, DriveContentSearchService::findRankClass($this->buildNode('Meine Lernkarten.pdf'), true, null, $query, 1, 0.0));
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_PHRASE, DriveContentSearchService::findRankClass($this->buildNode('Alte Lernkarten Bio.pdf'), true, null, DriveNode::foldName('Lernkarten Bio'), 2, 0.0));
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_NAME_PREFIX, DriveContentSearchService::findRankClass($this->buildNode('Lernkarten.pdf'), true, null, DriveNode::foldName('lernk'), 1, 0.0), 'a prefix typed so far');
    }

    public function testIndexHitsRankByWordsBeforeMeaning(): void
    {
        $query = DriveNode::foldName('Aktion Frühling gewinnen');
        $wordsHit = $this->buildIndexHit(4, isSparse: true, denseScore: null);
        $meaningHit = $this->buildIndexHit(5, isSparse: false, denseScore: 0.6);
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_ALL_WORDS, DriveContentSearchService::findRankClass($this->buildNode('a.pdf'), false, $wordsHit, $query, 3, 1.0));
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_SOME_WORDS, DriveContentSearchService::findRankClass($this->buildNode('a.pdf'), false, $wordsHit, $query, 3, 1 / 3));
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_MEANING, DriveContentSearchService::findRankClass($this->buildNode('b.png'), false, $meaningHit, $query, 3, 0.0));
        $describedHit = $this->buildIndexHit(6, isSparse: true, denseScore: 0.5);
        $describedNode = $this->buildNode('c.png', 'Die Aktion Frühling gewinnen: Plakat');
        $this->assertSame(DriveContentSearchHit::RANK_CLASS_PHRASE, DriveContentSearchService::findRankClass($describedNode, false, $describedHit, $query, 3, 1.0), 'the phrase in the description');
        $this->assertSame(1.0, DriveContentSearchService::findWordCoverage($wordsHit, 1, null), 'one word: held or not');
        $this->assertSame(2 / 3, DriveContentSearchService::findWordCoverage($wordsHit, 3, 2));
        $this->assertSame(1 / 3, DriveContentSearchService::findWordCoverage($wordsHit, 3, null), 'a words hit holds one word at least');
        $this->assertSame(0.0, DriveContentSearchService::findWordCoverage($meaningHit, 3, null));
    }

    public function testTheQualityCutKeepsMeaningNearTheBestAndWordsNearTheBestCoverage(): void
    {
        $this->assertSame(0.37, DriveContentIndexSettings::fromArray([])->meaningMinScore, 'from 3.15.5 (the replay calibration)');
        // the rule with the earlier minimum: the similarities below are shaped for it
        $settings = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningMinScore' => 0.32]]);
        $candidates = DriveContentSearchCandidates::fromCandidates([
            $this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_MEANING, 0.36, 0.0),
            $this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.33, 0.0),
            $this->buildCandidate(3, DriveContentSearchHit::RANK_CLASS_MEANING, 0.30, 0.0),
            $this->buildCandidate(4, DriveContentSearchHit::RANK_CLASS_ALL_WORDS, null, 1.0),
            $this->buildCandidate(5, DriveContentSearchHit::RANK_CLASS_SOME_WORDS, null, 1 / 3),
            $this->buildCandidate(6, DriveContentSearchHit::RANK_CLASS_SOME_WORDS, null, 2 / 3),
            $this->buildCandidate(7, DriveContentSearchHit::RANK_CLASS_NAME_PREFIX, null, 0.0),
        ]);
        DriveContentSearchService::markHitsBelowQualityCut($candidates, $settings);
        $belowCutByNodeId = [];
        foreach ($candidates->getElements() as $candidate) {
            $belowCutByNodeId[$candidate->hit->driveNodeId] = $candidate->hit->isBelowCut;
        }
        $this->assertSame([1 => false, 2 => false, 3 => true, 4 => false, 5 => true, 6 => true, 7 => false], $belowCutByNodeId);

        // a query nothing matches (no words; the best meaning far off): every meaning hit is cut, the answer is empty
        $farOff = DriveContentSearchCandidates::fromCandidates([$this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_MEANING, 0.28, 0.0), $this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.27, 0.0)]);
        DriveContentSearchService::markHitsBelowQualityCut($farOff, $settings);
        foreach ($farOff->getElements() as $candidate) {
            $this->assertTrue($candidate->hit->isBelowCut);
        }

        $configured = DriveContentIndexSettings::fromArray(['qualityCut' => ['enabled' => false, 'meaningMinScore' => 0.4, 'meaningRelativeMargin' => 0.1, 'minWordCoverage' => 0.3, 'maxWordCoverageGap' => 0.5]]);
        $this->assertFalse($configured->isQualityCutEnabled);
        $this->assertSame([0.4, 0.1, 0.3, 0.5], [$configured->meaningMinScore, $configured->meaningRelativeMargin, $configured->minWordCoverage, $configured->maxWordCoverageGap]);
        $this->assertSame(0.25, $settings->denseScoreThreshold);
        $this->assertStringContainsString('web search query', $settings->queryPrefix);
    }

    public function testTheContentWordsOfAQuestion(): void
    {
        $this->assertSame(['aktion', 'fruhling', 'gewinnen'], DriveSparseTextEncoder::findQueryContentTokens('Was gibt es bei der Aktion im Frühling zu gewinnen?'));
        $this->assertSame(['the', 'who'], DriveSparseTextEncoder::findQueryContentTokens('the who'), 'function words only: kept');
    }

    public function testHighlightsAreWholeWordsInUtf16CodeUnits(): void
    {
        if (!class_exists(DriveTextRanges::class)) {
            $this->markTestSkipped('the installed mgamadeus/ddd-clouddrive has no highlight ranges yet');
        }
        $ranges = DriveTextRanges::findWordRanges('😀 Augen-Bild über Auge.jpg', ['auge', 'uber']);
        $this->assertSame([[3, 5], [14, 4], [19, 4]], array_map(static fn ($range): array => [$range->start, $range->length], array_values($ranges->getElements())));
        $insideName = DriveTextRanges::findWordRanges('Lernkarten.pdf', ['karten'], true);
        $this->assertSame([[0, 10]], array_map(static fn ($range): array => [$range->start, $range->length], array_values($insideName->getElements())));
        $this->assertSame(0, DriveTextRanges::findWordRanges('Lernkarten.pdf', ['karten'])->count(), 'a passage matches word starts only');
    }

    public function testPassagesEndOnWholeWordsAndTextFilesKnowTheLine(): void
    {
        $driveDocumentText = DriveDocumentText::forPages(["erste Zeile\nzweite Zeile mit Auge\ndritte Zeile"]);
        $this->assertSame('Zeile mit Auge', $driveDocumentText->findPassage(19, 12), 'a cut word at both ends is completed');
        $this->assertSame(2, $driveDocumentText->findLineOfOffset(19));
        $this->assertSame(1, $driveDocumentText->findLineOfOffset(0));
        $paged = DriveDocumentText::forPages(['seite eins', "seite zwei\nmit Linie"]);
        $this->assertSame(2, $paged->findLineOfOffset(mb_strlen("seite eins\fseite zwei\nm")), 'the line within its page');
        $this->assertSame(DriveContentSearchHit::PAGE_KIND_SLIDE, DriveContentSearchService::findPageKind('PRESENTATION'));
        $this->assertSame(DriveContentSearchHit::PAGE_KIND_SHEET, DriveContentSearchService::findPageKind('SPREADSHEET'));
        $this->assertSame(DriveContentSearchHit::PAGE_KIND_PAGE, DriveContentSearchService::findPageKind('PDF'));
    }

    protected function buildNode(string $name, ?string $description = null): DriveNode
    {
        $driveNode = new DriveNode();
        $driveNode->name = $name;
        $driveNode->description = $description;
        return $driveNode;
    }

    protected function buildIndexHit(int $driveNodeId, bool $isSparse, ?float $denseScore): DriveIndexHit
    {
        $payload = ['tenantId' => 't', 'driveNodeId' => $driveNodeId, 'driveSpaceId' => 1, 'kind' => 'CONTENT'];
        $driveIndexHits = DriveQdrantContentIndex::fuseRankings(
            $denseScore !== null ? [['id' => 'd' . $driveNodeId, 'score' => $denseScore, 'payload' => $payload]] : [],
            $isSparse ? [['id' => 's' . $driveNodeId, 'score' => 2.0, 'payload' => $payload]] : [],
            10,
            't'
        );
        return array_values($driveIndexHits->getElements())[0];
    }

    /** @return array{hit: DriveContentSearchHit, indexHit: ?DriveIndexHit, wordCoverage: float} */
    protected function buildCandidate(int $driveNodeId, string $rankClass, ?float $denseScore, float $wordCoverage): DriveContentSearchCandidate
    {
        $driveContentSearchHit = new DriveContentSearchHit();
        $driveContentSearchHit->driveNodeId = $driveNodeId;
        $driveContentSearchHit->rankClass = $rankClass;
        return DriveContentSearchCandidate::create($driveContentSearchHit, $denseScore !== null ? $this->buildIndexHit($driveNodeId, false, $denseScore) : null, $wordCoverage);
    }
}
