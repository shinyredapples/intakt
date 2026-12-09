<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Git\Contract\NetworkGit;
use Intakt\Core\Git\Contract\NetworkGitFailed;
use Intakt\Core\Review\Contract\ChangeReviewRequest;
use Intakt\Core\Review\Contract\ChangeReviews;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\IdentityAtHead;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadNotFetched;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\PullRequestHeadFetch;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\IdentityAtHeadHandler;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\LocalChangeReview;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\StartReviewAtHeadHandler;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// A local bare repository stands in for GitHub, so the fetch of a pull request's head runs without a network.
#[CoversClass(PullRequestHeadFetch::class)]
#[CoversClass(LocalGitForge::class)]
#[CoversClass(HeadNotFetched::class)]
#[UsesClass(LocalChangeReview::class)]
#[UsesClass(StartReviewAtHeadHandler::class)]
#[UsesClass(IdentityAtHeadHandler::class)]
#[UsesClass(NetworkGit::class)]
#[UsesClass(NetworkGitFailed::class)]
#[UsesClass(LocalRepository::class)]
#[UsesClass(NameStatusParser::class)]
final class PullRequestHeadFetchTest extends TestCase
{
    private const string PULL_REQUEST = 'https://github.com/acme/shop/pull/7';

    private TemporaryRepository $author;
    private string $remote;
    private string $clone;

    public function testAHeadUnknownToTheCloneButOnTheRemoteIsFetchedAndReviewedInTheSameAttempt(): void
    {
        $head = $this->pushPullRequestHead();
        $seen = null;
        $reviews = self::createStub(ChangeReviews::class);
        $reviews->method('start')->willReturnCallback(static function (ChangeReviewRequest $request) use (&$seen): string {
            $seen = $request;

            return 'round-1';
        });

        $queued = new StartReviewAtHeadHandler($this->review($reviews))($this->startAt($head));

        assert($seen instanceof ChangeReviewRequest);
        self::assertSame('round-1', $queued->roundId);
        self::assertSame($head, $seen->identity->commits->head->hash);
        self::assertFileExists($queued->checkoutRoot.'/src/Feature.php');
        self::assertStringContainsString('src/Feature.php', $seen->diff);
        $this->removeSnapshot($queued->checkoutRoot);
    }

    public function testTheIdentityAtAHeadUnknownToTheCloneIsReadAfterTheFetch(): void
    {
        $reviewed = $this->pushPullRequestHead();
        $this->git($this->clone, 'fetch', '--quiet', 'origin', '+refs/pull/7/head:refs/remotes/origin/pull/7');
        $this->author->commitFile('src/Feature.php', "<?php\nreturn 1;\n");
        $next = $this->push('refs/pull/7/head');

        $answer = new IdentityAtHeadHandler($this->review(self::createStub(ChangeReviews::class)))(new IdentityAtHead($this->startAt($next), new CommitId($reviewed)));

        self::assertSame($next, $answer->identity->commits->head->hash);
    }

    public function testTheDiffHoldsOnlyThePullRequestsOwnChangesWhenTheRemotesBaseMovedAfterTheClone(): void
    {
        $this->author->commitFile('src/OnMain.php', "<?php\n");
        $this->push('refs/heads/main');
        $head = $this->pushPullRequestHead();
        // Fetched by hand, because a fetch outside Intakt brings the head but never moves local main, which is how the live instance diffed against the clone's first commit.
        $this->git($this->clone, 'fetch', '--quiet', 'origin', '+refs/pull/7/head:refs/remotes/origin/pull/7');
        $seen = null;
        $reviews = self::createStub(ChangeReviews::class);
        $reviews->method('start')->willReturnCallback(static function (ChangeReviewRequest $request) use (&$seen): string {
            $seen = $request;

            return 'round-1';
        });

        $queued = new StartReviewAtHeadHandler($this->review($reviews))($this->startAt($head));

        assert($seen instanceof ChangeReviewRequest);
        self::assertStringContainsString('src/Feature.php', $seen->diff);
        self::assertStringNotContainsString('src/OnMain.php', $seen->diff);
        $this->removeSnapshot($queued->checkoutRoot);
    }

    public function testABaseThatCannotBeBroughtCurrentStartsNoRound(): void
    {
        $head = $this->pushPullRequestHead();
        $this->git($this->clone, 'fetch', '--quiet', 'origin', '+refs/pull/7/head:refs/remotes/origin/pull/7');
        new Filesystem()->remove($this->remote);
        $reviews = $this->createMock(ChangeReviews::class);
        $reviews->expects(self::never())->method('start');

        $failure = $this->failureOf(fn () => new StartReviewAtHeadHandler($this->review($reviews))($this->startAt($head)));

        self::assertInstanceOf(NetworkGitFailed::class, $failure->getPrevious());
    }

    public function testAHeadTheRemoteDoesNotHoldIsAWaitForTheHeadAndStartsNoRound(): void
    {
        $this->pushPullRequestHead();
        $reviews = $this->createMock(ChangeReviews::class);
        $reviews->expects(self::never())->method('start');

        $failure = $this->failureOf(fn () => new StartReviewAtHeadHandler($this->review($reviews))($this->startAt(str_repeat('a', 40))));

        self::assertInstanceOf(HeadNotFetched::class, $failure->getPrevious());
        self::assertNull($failure->getPrevious()->getPrevious());
    }

    public function testAFetchThatFailsIsAWaitForTheHeadWithTheFetchFailureAsItsCause(): void
    {
        $head = $this->pushPullRequestHead();
        new Filesystem()->remove($this->remote);

        $failure = $this->failureOf(fn () => new StartReviewAtHeadHandler($this->review(self::createStub(ChangeReviews::class)))($this->startAt($head)));

        self::assertInstanceOf(HeadNotFetched::class, $failure->getPrevious());
        self::assertInstanceOf(NetworkGitFailed::class, $failure->getPrevious()->getPrevious());
    }

    public function testALocalBranchIsNeverFetched(): void
    {
        $head = $this->pushPullRequestHead();
        $start = new StartReviewAtHead(new StartReview('alpha', 'Add the thing.', new RequestedRound('7', null, new ChangeSource($this->clone, 'main'))), new CommitId($head));

        $failure = $this->failureOf(fn () => new StartReviewAtHeadHandler($this->review(self::createStub(ChangeReviews::class)))($start));

        self::assertInstanceOf(HeadNotFetched::class, $failure->getPrevious());
        self::assertSame('', $this->git($this->clone, 'for-each-ref', 'refs/remotes/origin/pull'));
    }

    protected function setUp(): void
    {
        $this->author = new TemporaryRepository();
        $this->author->commitFile('README.md', "base\n");
        $this->remote = sys_get_temp_dir().'/intakt-remote-'.bin2hex(random_bytes(6));
        $this->clone = sys_get_temp_dir().'/intakt-clone-'.bin2hex(random_bytes(6));
        $this->git(sys_get_temp_dir(), 'init', '--quiet', '--bare', '--initial-branch=main', $this->remote);
        $this->push('refs/heads/main');
        $this->git(sys_get_temp_dir(), 'clone', '--quiet', $this->remote, $this->clone);
    }

    protected function tearDown(): void
    {
        $this->author->remove();
        new Filesystem()->remove([$this->remote, $this->clone]);
    }

    // Pushed after the clone was made, so only the remote holds it, as GitHub does for a head the watcher reads before any fetch.
    private function pushPullRequestHead(): string
    {
        $this->author->checkoutNewBranch('feature');
        $this->author->commitFile('src/Feature.php', "<?php\n");

        return $this->push('refs/pull/7/head');
    }

    private function review(ChangeReviews $reviews): LocalChangeReview
    {
        $reviewer = new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10);
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn(new Panel([$reviewer], QuorumPolicy::All));

        // A mock clock, so the retries of a failing fetch do not sleep.
        return new LocalChangeReview($panels, $reviews, fetch: new PullRequestHeadFetch(new NetworkGit(new MockClock(), new NullLogger())));
    }

    private function startAt(string $head): StartReviewAtHead
    {
        return new StartReviewAtHead(new StartReview('alpha', 'Add the thing.', new RequestedRound(self::PULL_REQUEST, null, new ChangeSource($this->clone, 'main'))), new CommitId($head));
    }

    private function removeSnapshot(string $snapshot): void
    {
        new LocalGitForge(LocalRepository::existingAt($this->clone, 'main'), new NameStatusParser())->removeSnapshot($snapshot);
    }

    private function git(string $directory, string ...$arguments): string
    {
        $process = new Process(['git', '-c', 'protocol.file.allow=always', ...$arguments], $directory, ['GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GIT_INDEX_FILE' => false]);
        $process->mustRun();

        return trim($process->getOutput());
    }

    private function push(string $ref): string
    {
        $this->git($this->author->path, 'push', '--quiet', '--force', $this->remote, 'HEAD:'.$ref);

        return $this->git($this->author->path, 'rev-parse', 'HEAD');
    }

    private function failureOf(callable $start): ForgeReadFailed
    {
        try {
            $start();
        } catch (ForgeReadFailed $failure) {
            return $failure;
        }

        self::fail('The start did not fail.');
    }
}
