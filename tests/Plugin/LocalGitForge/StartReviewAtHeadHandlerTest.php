<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ChangeReviewRequest;
use Intakt\Core\Review\Contract\ChangeReviews;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\HeadIdentity;
use Intakt\Core\Review\Contract\IdentityAtHead;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ClosedPullRequestStop;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadMoveKind;
use Intakt\Plugin\Forge\Contract\PullRequestClosed;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\CleanupOnStop;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\IdentityAtHeadHandler;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\LocalChangeReview;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewChangeInput;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\StartReviewAtHeadHandler;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[CoversClass(StartReviewAtHeadHandler::class)]
#[CoversClass(ClosedPullRequestStop::class)]
#[CoversClass(IdentityAtHeadHandler::class)]
#[CoversClass(StartReviewAtHead::class)]
#[CoversClass(IdentityAtHead::class)]
#[CoversClass(HeadIdentity::class)]
#[UsesClass(LocalChangeReview::class)]
#[UsesClass(LocalGitForge::class)]
#[UsesClass(LocalRepository::class)]
#[UsesClass(NameStatusParser::class)]
#[UsesClass(ReviewChangeInput::class)]
#[UsesClass(CleanupOnStop::class)]
#[UsesClass(StartReview::class)]
#[UsesClass(QueuedRound::class)]
final class StartReviewAtHeadHandlerTest extends TestCase
{
    private TemporaryRepository $repository;
    private string $checked;
    private ?BranchChangeState $state = null;

    public function testTheRoundReviewsTheHeadTheCallerCheckedEvenWhenTheBranchHasMovedPastIt(): void
    {
        $this->repository->commitFile('src/Unchecked.php', "<?php\n");
        $seen = null;
        $reviews = self::createStub(ChangeReviews::class);
        $reviews->method('start')->willReturnCallback(static function (ChangeReviewRequest $request) use (&$seen): string {
            $seen = $request;

            return 'round-1';
        });

        $this->handler($reviews)($this->startAt($this->checked));

        assert($seen instanceof ChangeReviewRequest);
        self::assertSame($this->checked, $seen->identity->commits->head->hash);
        self::assertFileDoesNotExist($seen->checkoutRoot.'/src/Unchecked.php');
        $this->removeSnapshot($seen->checkoutRoot);
    }

    public function testTheStartAnswersTheQueuedRoundWithTheSnapshotItKept(): void
    {
        $reviews = self::createStub(ChangeReviews::class);
        $reviews->method('start')->willReturn('round-1');

        $queued = $this->handler($reviews)($this->startAt($this->checked));

        self::assertSame('round-1', $queued->roundId);
        self::assertFileExists($queued->checkoutRoot.'/src/Feature.php');
        $this->removeSnapshot($queued->checkoutRoot);
    }

    public function testARoundOnAHeadThatIsNotInTheRepositoryIsNotStarted(): void
    {
        $reviews = self::createStub(ChangeReviews::class);
        $reviews->method('start')->willReturn('round-1');

        $this->expectException(ForgeReadFailed::class);

        $this->handler($reviews)($this->startAt(str_repeat('a', 40)));
    }

    /**
     * @return iterable<string, array{BranchChangeState}>
     */
    public static function closedStates(): iterable
    {
        yield 'merged' => [BranchChangeState::Merged];
        yield 'closed without a merge' => [BranchChangeState::ClosedUnmerged];
    }

    // At a head that is in no repository, so a start that read the diff would fail with ForgeReadFailed instead.
    #[DataProvider('closedStates')]
    public function testAPullRequestClosedBeforeItsStartStopsBeforeItsDiffIsReadAndLogsWhy(BranchChangeState $state): void
    {
        $this->state = $state;
        $log = new BufferingLogger();
        $reviews = self::createStub(ChangeReviews::class);
        $reviews->method('start')->willReturn('round-1');

        try {
            $this->handler($reviews, $log)($this->startAt(str_repeat('a', 40)));
            self::fail('The start of a closed pull request must stop.');
        } catch (PullRequestClosed $stopped) {
        }

        self::assertSame('The pull request "7" is '.$state->value.', so its review does not start.', $stopped->getMessage());
        self::assertSame([['info', 'The pull request {change} of {project} is {state}, so its review at {head} stops before its diff is read.', ['change' => '7', 'project' => 'alpha', 'state' => $state->value, 'head' => str_repeat('a', 40)]]], $log->cleanLogs());
    }

    public function testAnOpenPullRequestStartsItsRoundWithoutALogLine(): void
    {
        $this->state = BranchChangeState::Open;
        $log = new BufferingLogger();
        $reviews = self::createStub(ChangeReviews::class);
        $reviews->method('start')->willReturn('round-1');

        $queued = $this->handler($reviews, $log)($this->startAt($this->checked));

        self::assertSame(['round-1', []], [$queued->roundId, $log->cleanLogs()]);
        $this->removeSnapshot($queued->checkoutRoot);
    }

    public function testAStartWhoseCallerReadThePullRequestOpenDoesNotReadItAgain(): void
    {
        $pullRequests = self::createStub(PullRequestStates::class);
        $pullRequests->method('stateOf')->willThrowException(new ForgeReadFailed('The state must not be read again.'));
        $reviews = self::createStub(ChangeReviews::class);
        $reviews->method('start')->willReturn('round-1');

        $queued = $this->handler($reviews, pullRequests: $pullRequests)($this->startAt($this->checked)->afterAnOpenRead());

        self::assertSame('round-1', $queued->roundId);
        $this->removeSnapshot($queued->checkoutRoot);
    }

    // At a head that is in no repository, so a start that fetched the head first would fail with the fetch's own message instead.
    public function testAStartWhosePullRequestCannotBeReadFailsBeforeItFetchesTheHead(): void
    {
        $pullRequests = self::createStub(PullRequestStates::class);
        $pullRequests->method('stateOf')->willThrowException(new ForgeReadFailed('GitHub answered 502 to the pull request.'));
        $started = false;
        $reviews = self::createStub(ChangeReviews::class);
        $reviews->method('start')->willReturnCallback(static function () use (&$started): string {
            $started = true;

            return 'round-1';
        });

        try {
            $this->handler($reviews, pullRequests: $pullRequests)($this->startAt(str_repeat('a', 40)));
            self::fail('A start whose pull request cannot be read must fail.');
        } catch (ForgeReadFailed $failure) {
        }

        self::assertSame(['GitHub answered 502 to the pull request.', false], [$failure->getMessage(), $started]);
    }

    public function testTheIdentityAtANewHeadIsReadWithTheMoveSinceTheReviewedHead(): void
    {
        $next = $this->repository->commitFile('src/Feature.php', "<?php\nreturn 1;\n");

        $answer = new IdentityAtHeadHandler($this->review(self::createStub(ChangeReviews::class)))(new IdentityAtHead($this->startAt($next), new CommitId($this->checked)));

        self::assertSame($next, $answer->identity->commits->head->hash);
        self::assertSame(HeadMoveKind::Commits, $answer->move->kind);
        self::assertSame(['src/Feature.php'], [...$answer->move->paths]);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('README.md', "base\n");
        $this->repository->checkoutNewBranch('7');
        $this->checked = $this->repository->commitFile('src/Feature.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    // The state is null by default, because the local branch "7" of these tests names no pull request.
    private function handler(ChangeReviews $reviews, ?LoggerInterface $log = null, ?PullRequestStates $pullRequests = null): StartReviewAtHeadHandler
    {
        if (!$pullRequests instanceof PullRequestStates) {
            $pullRequests = self::createStub(PullRequestStates::class);
            $pullRequests->method('stateOf')->willReturn($this->state);
        }

        return new StartReviewAtHeadHandler(new ClosedPullRequestStop($pullRequests, $log ?? new NullLogger()), $this->review($reviews));
    }

    private function review(ChangeReviews $reviews): LocalChangeReview
    {
        $reviewer = new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10);
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn(new Panel([$reviewer], QuorumPolicy::All));

        return new LocalChangeReview($panels, $reviews);
    }

    private function startAt(string $head): StartReviewAtHead
    {
        return new StartReviewAtHead(new StartReview('alpha', 'Add the thing.', new RequestedRound('7', null, new ChangeSource($this->repository->path, 'main'))), new CommitId($head));
    }

    private function removeSnapshot(string $snapshot): void
    {
        new LocalGitForge(LocalRepository::existingAt($this->repository->path, 'main'), new NameStatusParser())->removeSnapshot($snapshot);
    }
}
