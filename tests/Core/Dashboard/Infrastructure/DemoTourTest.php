<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReviewerOutcome;
use Intakt\Core\Dashboard\Domain\TourCaption;
use Intakt\Core\Dashboard\Domain\TourStage;
use Intakt\Core\Dashboard\Infrastructure\DemoTour;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Dashboard\UseCase\CreateDemoProject\CreateDemoProjectCommand;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(DemoTour::class)]
#[CoversClass(TourStage::class)]
#[CoversClass(TourCaption::class)]
#[CoversClass(LedgerReviewPages::class)]
#[CoversClass(LedgerRounds::class)]
#[UsesClass(Review::class)]
#[UsesClass(ReviewedRound::class)]
#[UsesClass(ReviewerOutcome::class)]
#[UsesClass(ReplayMarks::class)]
#[UsesClass(RoundPayloads::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(ChangeDecision::class)]
#[UsesClass(FailureInWords::class)]
final class DemoTourTest extends TestCase
{
    private const string DEMO = CreateDemoProjectCommand::NAME;

    private DashboardLedger $ledger;

    /** @var list<string> */
    private array $replays = [self::DEMO];

    /** @var array<string, ReplayMark> */
    private array $storedMarks = [];

    private ReplayMarkBus $marks;

    private CountedRoundEndings $endings;

    private int $statusReads = 0;

    public function testOutsideTheComposeDemoThereIsNoCaptionAtAll(): void
    {
        $this->startRound('r1', 1);

        self::assertNull($this->tour('')->caption());
    }

    public function testOnTheComposeDemoBeforeADemoRunTheCaptionHasNoStage(): void
    {
        self::assertEquals(TourCaption::beforeTheRun(), $this->tour()->caption());
    }

    public function testAnotherProjectsReviewIsNoDemoRun(): void
    {
        $this->ledger->startRound('r1', 'sample');

        self::assertFalse($this->caption()->isPlayed());
    }

    public function testADemoProjectThatIsNoReplayHasNoDemoRun(): void
    {
        $this->replays = [];
        $this->startRound('r1', 1);

        self::assertFalse($this->caption()->isPlayed());
    }

    public function testAStartedRoundWithNoReviewerYetIsTheStageWhereTheChangeArrives(): void
    {
        $this->startRound('r1', 1);

        self::assertSame(TourStage::ChangeArrives, $this->caption()->stage);
    }

    public function testTheCaptionLinksTheLatestRoundOfTheDemoRun(): void
    {
        $this->startRound('r1', 1);
        $this->judge('r1', ['f1']);
        $this->startRound('r2', 2);

        self::assertSame('r2', $this->caption()->round);
    }

    public function testReviewersStillReadingWithNoVerdictAreTheReadingStage(): void
    {
        $this->startRound('r1', 1);
        $this->startReviewer('r1', 'correctness');
        $this->startReviewer('r1', 'security');

        self::assertSame(TourStage::ReviewersRead, $this->caption()->stage);
    }

    public function testOneVerdictWhileAnotherReviewerReadsIsTheStageWhereFindingsArrive(): void
    {
        $this->startRound('r1', 1);
        $this->startReviewer('r1', 'correctness');
        $this->startReviewer('r1', 'security');
        $this->answer('r1', 'correctness', 2);

        self::assertSame(TourStage::FindingsArrive, $this->caption()->stage);
    }

    public function testAVerdictWhileAReviewerOfThePanelHasNotStartedIsStillTheStageWhereFindingsArrive(): void
    {
        $this->startRound('r1', 1);
        $this->startReviewer('r1', 'correctness');
        $this->answer('r1', 'correctness', 2);

        self::assertSame(TourStage::FindingsArrive, $this->caption()->stage);
    }

    public function testWhileTheReviewersReadTheCaptionHoldsTheReviewersOfTheLatestRound(): void
    {
        $this->startRound('r1', 1);
        $this->startReviewer('r1', 'correctness');
        $this->startReviewer('r1', 'security');

        self::assertSame(['correctness', 'security'], array_map(static fn (ReviewerOutcome $outcome): string => $outcome->role, $this->caption()->reviewers));
    }

    public function testWhileFindingsArriveTheCaptionStillHoldsTheReviewers(): void
    {
        $this->startRound('r1', 1);
        $this->startReviewer('r1', 'correctness');
        $this->startReviewer('r1', 'security');
        $this->answer('r1', 'correctness', 2);

        self::assertCount(2, $this->caption()->reviewers);
    }

    public function testOnceEveryReviewerAnsweredTheCaptionNamesNoReviewer(): void
    {
        $this->startRound('r1', 1);
        $this->startReviewer('r1', 'correctness');
        $this->startReviewer('r1', 'security');
        $this->answer('r1', 'correctness', 2);
        $this->answer('r1', 'security', 0);

        self::assertSame([], $this->caption()->reviewers);
    }

    public function testEveryReviewerAnsweredIsTheJudgesStage(): void
    {
        $this->startRound('r1', 1);
        $this->startReviewer('r1', 'correctness');
        $this->startReviewer('r1', 'security');
        $this->answer('r1', 'correctness', 2);
        $this->answer('r1', 'security', 0);

        self::assertSame(TourStage::VerdictStepWeighs, $this->caption()->stage);
    }

    public function testAJudgedFirstRoundIsTheActListStage(): void
    {
        $this->startRound('r1', 1);
        $this->judge('r1', ['f1']);

        self::assertSame(TourStage::RoundEnds, $this->caption()->stage);
    }

    public function testALaterRoundStartsAgainAtTheChangeArrivesStage(): void
    {
        $this->startRound('r1', 1);
        $this->judge('r1', ['f1']);
        $this->startRound('r2', 2);

        self::assertSame(TourStage::ChangeArrives, $this->caption()->stage);
    }

    public function testASecondRoundInProgressPassesTheReviewersStagesAgain(): void
    {
        $this->startRound('r1', 1);
        $this->judge('r1', ['f1']);
        $this->startRound('r2', 2);
        $this->startReviewer('r2', 'correctness');

        self::assertSame(TourStage::ReviewersRead, $this->caption()->stage);
    }

    public function testAJudgedSecondRoundWithNothingToFixIsTheLastStage(): void
    {
        $this->startRound('r1', 1);
        $this->judge('r1', ['f1']);
        $this->startRound('r2', 2);
        $this->judge('r2', []);

        self::assertSame(TourStage::RoundEnds, $this->caption()->stage);
        self::assertSame(5, TourStage::RoundEnds->number());
    }

    public function testAJudgedSecondRoundThatStillHasFindingsToFixIsTheActListStageAgain(): void
    {
        $this->startRound('r1', 1);
        $this->judge('r1', ['f1']);
        $this->startRound('r2', 2);
        $this->judge('r2', ['f2']);

        self::assertSame(TourStage::RoundEnds, $this->caption()->stage);
    }

    public function testTheStagesAreCountedInTheOrderARunPassesThem(): void
    {
        self::assertSame([1, 2, 3, 4, 5], array_map(static fn (TourStage $stage): int => $stage->number(), TourStage::cases()));
        self::assertSame(5, TourStage::count());
    }

    public function testEveryStageHasOneShortSentence(): void
    {
        foreach (TourStage::cases() as $stage) {
            self::assertMatchesRegularExpression('/^[A-Z][^.]*[.]$/', $stage->sentence());
            self::assertLessThanOrEqual(100, strlen($stage->sentence()));
        }
    }

    public function testTheLastStageSaysTheRoundIsCheckedInTheReviewPagesPlainWords(): void
    {
        self::assertSame('Checked: To fix lists what still needs changing.', TourStage::RoundEnds->sentence());
    }

    public function testEveryStageSentenceIsAtMostNineWords(): void
    {
        foreach (TourStage::cases() as $stage) {
            self::assertLessThanOrEqual(9, substr_count($stage->sentence(), ' ') + 1, $stage->value);
        }
    }

    #[DataProvider('unrelatedHistories')]
    public function testWithoutADemoRunTheCaptionReadsNoUnrelatedReviewHoweverLongTheHistory(int $reviews): void
    {
        $this->givenUnrelatedReviews($reviews);

        self::assertEquals(TourCaption::beforeTheRun(), $this->tour()->caption());
        self::assertSame(0, $this->ledger->fullReads());
        self::assertSame([], $this->marks->roundsAsked());
        self::assertSame([], $this->endings->roundsAsked());
        self::assertSame(0, $this->statusReads);
    }

    #[DataProvider('unrelatedHistories')]
    public function testWithADemoRunTheCaptionMarksAndLooksUpOnlyTheDemoRounds(int $reviews): void
    {
        $this->givenUnrelatedReviews($reviews);
        $this->startRound('r1', 1);

        self::assertSame(TourStage::ChangeArrives, $this->caption()->stage);
        self::assertSame(0, $this->ledger->fullReads());
        self::assertSame(['r1'], $this->marks->roundsAsked());
        self::assertSame(['r1'], $this->endings->roundsAsked());
        self::assertSame(1, $this->statusReads);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function unrelatedHistories(): iterable
    {
        yield '200 reviews' => [200];
        yield '855 reviews' => [855];
        yield '1,710 reviews' => [1_710];
    }

    public function testAnotherProjectsStartThatMentionsTheDemoProjectIsNoDemoRun(): void
    {
        $this->replays = [self::DEMO, 'sample'];
        $this->add(LedgerEventKind::ReviewStarted, ['round' => 'r1', 'project' => 'sample', 'reviewers' => 2, 'change' => self::DEMO, 'number' => 1]);

        self::assertFalse($this->caption()->isPlayed());
    }

    public function testADemoRunAfterAnotherProjectsStartThatMentionsTheDemoProjectIsStillCaptioned(): void
    {
        $this->add(LedgerEventKind::ReviewStarted, ['round' => 'r1', 'project' => 'sample', 'reviewers' => 2, 'change' => self::DEMO, 'number' => 1]);
        $this->startRound('r2', 1);

        self::assertSame('r2', $this->caption()->round);
    }

    public function testTheReviewWhoseFirstRoundStartedLastIsCaptionedNotTheNewestRound(): void
    {
        $this->startRoundOf('change-a', 'a1', 1);
        $this->startRoundOf('change-b', 'b1', 1);
        $this->startRoundOf('change-a', 'a2', 2);

        self::assertSame('b1', $this->caption()->round);
    }

    public function testTheLatestRoundOfTheOnlyDemoReviewIsCaptioned(): void
    {
        $this->startRoundOf('change-a', 'a1', 1);
        $this->startRoundOf('change-a', 'a2', 2);

        self::assertSame('a2', $this->caption()->round);
    }

    public function testAReviewWithALiveFirstRoundAndAReplayedLaterRoundIsBeforeTheRun(): void
    {
        $this->storedMarks = ['a1' => ReplayMark::Live, 'a2' => ReplayMark::Replay];
        $this->startRoundOf('change-a', 'a1', 1);
        $this->startRoundOf('change-a', 'a2', 2);

        self::assertEquals(TourCaption::beforeTheRun(), $this->caption());
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
        $this->endings = new CountedRoundEndings();
    }

    private function caption(): TourCaption
    {
        $caption = $this->tour()->caption();
        self::assertInstanceOf(TourCaption::class, $caption);

        return $caption;
    }

    private function startRound(string $round, int $number): void
    {
        $this->add(LedgerEventKind::ReviewStarted, ['round' => $round, 'project' => self::DEMO, 'reviewers' => 2, 'change' => 'sample-change', 'number' => $number]);
    }

    // Built with counted endings, marks and statuses, because the cost a long unrelated history must not add is a call per round to each of them.
    private function tour(string $composeService = 'intakt'): DemoTour
    {
        $this->marks = new ReplayMarkBus($this->replays, $this->storedMarks);
        $payloads = new LedgerPayloads(StoredSerializerFactory::create());
        $statuses = self::createStub(LatestRoundStatus::class);
        $statuses->method('ofRound')->willReturnCallback(function (): ?ReviewStatus {
            ++$this->statusReads;

            return null;
        });
        $pages = new LedgerReviewPages(new MockClock(), $this->ledger, new RoundPayloads($payloads), new RoundLedgerReading($this->ledger, $payloads, new ConfiguredPrices([])), new ChangeDecision(), new FailureInWords(), $this->endings, new ReplayMarks($this->marks), statuses: $statuses);

        return new DemoTour($pages, $composeService);
    }

    private function startRoundOf(string $change, string $round, int $number): void
    {
        $this->add(LedgerEventKind::ReviewStarted, ['round' => $round, 'project' => self::DEMO, 'reviewers' => 2, 'change' => $change, 'number' => $number]);
    }

    // Each its own one-round review of another project, because that is the history the board timed out on (#5329).
    private function givenUnrelatedReviews(int $reviews): void
    {
        foreach (range(1, $reviews) as $review) {
            $this->add(LedgerEventKind::ReviewStarted, ['round' => 'other-'.$review, 'project' => 'sample', 'reviewers' => 2, 'change' => 'change-'.$review, 'number' => 1]);
        }
    }

    private function startReviewer(string $round, string $role): void
    {
        $this->add(LedgerEventKind::ReviewerStarted, ['round' => $round, 'reviewer' => $round.'-'.$role, 'role' => $role, 'tier' => 'standard']);
    }

    private function answer(string $round, string $role, int $findings): void
    {
        $this->add(LedgerEventKind::VerdictReceived, ['round' => $round, 'reviewer' => $round.'-'.$role, 'role' => $role, 'tier' => 'standard', 'decision' => 0 === $findings ? 'approve' : 'changes', 'findings' => $findings]);
    }

    /**
     * @param list<string> $act
     */
    private function judge(string $round, array $act): void
    {
        $this->add(LedgerEventKind::JudgeDone, ['round' => $round, 'act' => $act, 'follow_ups' => [], 'findings' => array_map(static fn (string $id): array => ['id' => $id, 'severity' => 'P2', 'text' => 'Text of '.$id.'.'], $act)]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function add(LedgerEventKind $kind, array $payload): void
    {
        $this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)));
    }
}
