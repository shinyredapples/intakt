<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\Land;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Merge\Contract\LandingBoard;
use Intakt\Core\Merge\Contract\LandingHead;
use Intakt\Core\Merge\Infrastructure\StoredLandingBoards;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Merge\UseCase\Land\LandingReadiness;
use Intakt\Core\Merge\UseCase\Land\MergedHead;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Plugin\Forge\Contract\RoundStatusLabel;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Plugin\Forge\Contract\StatusLabels;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;

// The stored review status, the label mirror and the landing job on one database, because a label Intakt writes itself moves the update time the landing takes for a person's edit.
#[Group('persistence')]
#[CoversClass(StoredLatestRoundStatus::class)]
#[CoversClass(LandingBoard::class)]
#[CoversClass(LandingHead::class)]
#[CoversClass(StoredLandingBoards::class)]
#[UsesClass(LandHandler::class)]
#[UsesClass(LandingReadiness::class)]
#[UsesClass(MergedHead::class)]
#[UsesClass(RoundStatusMirror::class)]
#[UsesClass(SeenChange::class)]
#[UsesClass(WatcherLedger::class)]
final class StatusOfALandingMergeTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private LandingRig $rig;

    private RoundFixture $review;

    private RoundStatusMirror $mirror;

    private ?RoundStatusLabel $label = null;

    /**
     * @return iterable<string, array{bool, ReviewStatus, RoundStatusLabel}>
     */
    public static function ownerAsks(): iterable
    {
        yield 'approved by the owner' => [true, ReviewStatus::Approved, RoundStatusLabel::InReview];
        yield 'handed over by hand while the ask is still open' => [false, ReviewStatus::WaitingOnYou, RoundStatusLabel::WaitingOnYou];
    }

    // Listed between the push and the green answer, because that is when the watcher reads the status at a commit no review, ask or approval names.
    #[DataProvider('ownerAsks')]
    public function testAChangeWithAnOwnerAskListedAtItsMergeKeepsItsStatusAndLandsOnGreenCi(bool $approved, ReviewStatus $status, RoundStatusLabel $label): void
    {
        $this->protectedHeadIsLanding($approved);
        $before = $this->rig->world->pullUpdatedAt;
        $this->listAt(LandingRig::THIRD);
        $this->rig->clock->sleep(30);

        $this->mirror->reconcileOrThrow('alpha', new ChangeId(self::PULL));
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        $listed = $this->reviewStatus();
        $held = $this->rig->deliver($this->job());

        self::assertSame([$status, $label, null], [$listed, $this->label, $held]);
        self::assertEquals($before, $this->rig->world->pullUpdatedAt);
        self::assertContains('landing_slot_released alpha '.self::PULL.' merged', $this->rig->lines());
    }

    public function testAnotherSpellingOfThePullRequestReadsTheSameStatusDuringItsLanding(): void
    {
        $this->protectedHeadIsLanding(approved: true);
        $this->listAt(LandingRig::THIRD);

        self::assertSame(ReviewStatus::Approved, $this->review->latestStatus()->of('alpha', 'https://github.com/Acme/Widgets/pull/7/'));
    }

    public function testAnotherCommitListedDuringTheTurnIsInReview(): void
    {
        $this->protectedHeadIsLanding(approved: true);

        $this->listAt(LandingRig::SECOND);

        self::assertSame(ReviewStatus::InReview, $this->reviewStatus());
    }

    public function testAMergeWhoseTurnEndedWithoutLandingIsInReview(): void
    {
        $this->protectedHeadIsLanding(approved: true);
        $this->listAt(LandingRig::THIRD);
        $this->rig->world->mergedCi = [CiRunState::Failed];

        $this->rig->deliver($this->job());

        self::assertSame(ReviewStatus::InReview, $this->reviewStatus());
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->review = new RoundFixture(self::getContainer());
        $this->rig->world->preparing = static fn (BranchMerge $merge): PreparedMerge => new PreparedMerge($merge->project, $merge->branch, $merge->head, LandingRig::THIRD);
        $this->mirror = new RoundStatusMirror($this->review->latestStatus(), $this->rig->lockFactory, new NullLogger(), $this->forgeLabels());
    }

    // Reviewed, asked and labeled at the approved head, then pushed as its merge, so only the listing of that merge is left to the test.
    private function protectedHeadIsLanding(bool $approved): void
    {
        $this->review->publishedAtHead(self::PULL, LandingRig::FIRST);
        $round = $this->review->transactions()->latestPublicationOf('alpha', self::PULL)['id'] ?? self::fail('The round was not published.');
        $this->review->askTheOwnerAt(self::PULL, LandingRig::FIRST, $round->toRfc4122());
        if ($approved) {
            new WatcherLedger($this->review->ledger())->ownerDecided('alpha', $this->openAt(LandingRig::FIRST), new OwnerHeadDecision(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-12-19T09:00:00+00:00')));
        }

        $this->listAt(LandingRig::FIRST);
        $this->mirror->reconcileOrThrow('alpha', new ChangeId(self::PULL));
        $this->rig->hand('alpha', self::PULL, LandingRig::FIRST);
        self::assertNotNull($this->rig->deliver($this->job()));
    }

    private function listAt(string $head): void
    {
        $seen = $this->review->entities->find(SeenChange::class, ['project' => 'alpha', 'change' => self::PULL]);
        if (null === $seen) {
            $this->review->entities->persist(new SeenChange('alpha', self::PULL, $this->openAt($head)));
        }

        $seen?->see($this->openAt($head));
        $this->review->entities->flush();
    }

    private function openAt(string $head): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL), new CommitId($head), new DateTimeImmutable('2026-12-19T09:00:00+00:00'));
    }

    private function reviewStatus(): ?ReviewStatus
    {
        return $this->review->latestStatus()->of('alpha', self::PULL);
    }

    private function job(): Land
    {
        return new Land('alpha', self::PULL, LandingRig::FIRST, 1);
    }

    // Writes only a label that differs, because the GitHub plugin does too, and each write moves the pull request's update time as GitHub's does.
    private function forgeLabels(): StatusLabels
    {
        return new readonly class($this->writeLabel(...)) implements StatusLabels {
            /** @param Closure(?RoundStatusLabel): void $write */
            public function __construct(private Closure $write)
            {
            }

            public function match(string $project, ChangeId $change, ?RoundStatusLabel $wanted): void
            {
                ($this->write)($wanted);
            }
        };
    }

    private function writeLabel(?RoundStatusLabel $wanted): void
    {
        if ($wanted === $this->label) {
            return;
        }

        $this->label = $wanted;
        $this->rig->world->pullUpdatedAt = $this->rig->clock->now();
    }
}
