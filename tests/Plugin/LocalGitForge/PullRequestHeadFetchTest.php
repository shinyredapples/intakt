<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Git\Contract\NetworkGit;
use Intakt\Core\Git\Contract\NetworkGitFailed;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\BootState;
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
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadMoveKind;
use Intakt\Plugin\Forge\Contract\HeadNotFetched;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\BaseNotCurrent;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\PullRequestHeadFetch;
use Intakt\Plugin\LocalGitForge\UseCase\BootHead\InstanceBoot;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\IdentityAtHeadHandler;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\LocalChangeReview;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\StartReviewAtHeadHandler;
use Intakt\Tests\Core\Git\RecordingClock;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// A local bare repository stands in for GitHub, so the fetch of a pull request's head runs without a network.
#[CoversClass(PullRequestHeadFetch::class)]
#[CoversClass(LocalGitForge::class)]
#[CoversClass(HeadNotFetched::class)]
#[CoversClass(BaseNotCurrent::class)]
#[UsesClass(LocalChangeReview::class)]
#[UsesClass(InstanceBoot::class)]
#[UsesClass(RecordingBootJobs::class)]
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

        $queued = new StartReviewAtHeadHandler($this->openPullRequests(), new NullLogger(), $this->review($reviews))($this->startAt($head));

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

        $queued = new StartReviewAtHeadHandler($this->openPullRequests(), new NullLogger(), $this->review($reviews))($this->startAt($head));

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

        $failure = $this->failureOf(fn () => new StartReviewAtHeadHandler($this->openPullRequests(), new NullLogger(), $this->review($reviews))($this->startAt($head)));

        // A wait like a head not fetched, so the watcher counts no failure for it.
        self::assertInstanceOf(HeadNotFetched::class, $failure->getPrevious());
        self::assertInstanceOf(NetworkGitFailed::class, $failure->getPrevious()->getPrevious());
    }

    public function testATrustedHeadThatReachesTheCloneOnlyThroughTheFetchIsBooted(): void
    {
        $this->author->commitFile('bin/instance', "#!/bin/sh\n");
        $main = $this->push('refs/heads/main');
        $this->git($this->clone, 'pull', '--quiet', '--ff-only');
        $head = $this->pushPullRequestHead();
        $inputs = sys_get_temp_dir().'/intakt-boot-inputs-'.bin2hex(random_bytes(6));
        mkdir($inputs);
        $boot = new InstanceBoot(RecordingBootJobs::booted('{"status":"ready"}'), new Filesystem(), dirname(__DIR__, 3).'/docker/job/boot.sh', $inputs, fetch: new PullRequestHeadFetch(new NetworkGit(new MockClock(), new NullLogger())));

        try {
            $outcome = $boot->of(new BootAt('alpha', new ChangeSource($this->clone, 'main'), new CommitId($head), 'sha256:'.str_repeat('1', 64), new ChangeId(self::PULL_REQUEST)), new CommitId($main));
        } finally {
            new Filesystem()->remove($inputs);
        }

        self::assertSame(BootState::Booted, $outcome->state, $outcome->reason);
    }

    public function testAnSshOriginIsNeverFetchedAndAHeadAlreadyLocalStartsTheRound(): void
    {
        $head = $this->pushPullRequestHead();
        $this->git($this->clone, 'fetch', '--quiet', 'origin', '+refs/pull/7/head:refs/remotes/origin/pull/7');
        // Unreachable and refused by NetworkGit's protocol list, so any fetch would fail the start.
        $this->git($this->clone, 'remote', 'set-url', 'origin', 'git@github.com:acme/shop.git');
        $reviews = $this->createMock(ChangeReviews::class);
        $reviews->expects(self::once())->method('start')->willReturn('round-1');

        $queued = new StartReviewAtHeadHandler($this->openPullRequests(), new NullLogger(), $this->review($reviews))($this->startAt($head));

        self::assertSame('round-1', $queued->roundId);
        self::assertSame('', $this->git($this->clone, 'for-each-ref', 'refs/intakt/pull'));
        $this->removeSnapshot($queued->checkoutRoot);
    }

    public function testAnOriginWhoseFirstUrlIsSshIsNeverFetchedWhateverUrlsFollowIt(): void
    {
        $head = $this->pushPullRequestHead();
        $this->git($this->clone, 'fetch', '--quiet', 'origin', '+refs/pull/7/head:refs/remotes/origin/pull/7');
        // Git fetches from the first URL, so a local path added after it must not make Intakt fetch from the SSH one.
        $this->git($this->clone, 'remote', 'set-url', 'origin', 'git@github.com:acme/shop.git');
        $this->git($this->clone, 'config', '--add', 'remote.origin.url', $this->remote);
        $reviews = $this->createMock(ChangeReviews::class);
        $reviews->expects(self::once())->method('start')->willReturn('round-1');

        $queued = new StartReviewAtHeadHandler($this->openPullRequests(), new NullLogger(), $this->review($reviews))($this->startAt($head));

        self::assertSame('round-1', $queued->roundId);
        self::assertSame('', $this->git($this->clone, 'for-each-ref', 'refs/intakt/pull'));
        $this->removeSnapshot($queued->checkoutRoot);
    }

    public function testARelativeLocalOriginIsNeverFetchedAndItsMissingHeadWaits(): void
    {
        // Git records an absolute path when it clones a local source, so only a hand-edited config holds a relative one, and Git would resolve it against a directory Intakt does not choose.
        $this->git($this->clone, 'remote', 'set-url', 'origin', '../'.basename($this->remote));
        $head = $this->pushPullRequestHead();

        $failure = $this->failureOf(fn () => new StartReviewAtHeadHandler($this->openPullRequests(), new NullLogger(), $this->review(self::createStub(ChangeReviews::class)))($this->startAt($head)));

        self::assertInstanceOf(HeadNotFetched::class, $failure->getPrevious());
        self::assertSame('', $this->git($this->clone, 'for-each-ref', 'refs/intakt/pull'));
    }

    public function testATrustedHeadTheFetchCannotBringInIsAWaitAndNoCrashedBoot(): void
    {
        $this->author->commitFile('bin/instance', "#!/bin/sh\n");
        $main = $this->push('refs/heads/main');
        $this->git($this->clone, 'pull', '--quiet', '--ff-only');
        $this->author->checkoutNewBranch('feature');
        $this->author->commitFile('src/Feature.php', "<?php\n");
        // On a branch the fetch never reads, so the head stays missing after it.
        $head = $this->push('refs/heads/feature');
        $boot = new InstanceBoot(RecordingBootJobs::booted('{"status":"ready"}'), new Filesystem(), dirname(__DIR__, 3).'/docker/job/boot.sh', sys_get_temp_dir(), fetch: new PullRequestHeadFetch(new NetworkGit(new MockClock(), new NullLogger())));

        $failure = $this->failureOf(fn () => $boot->of(new BootAt('alpha', new ChangeSource($this->clone, 'main'), new CommitId($head), 'sha256:'.str_repeat('1', 64), new ChangeId(self::PULL_REQUEST)), new CommitId($main)));

        self::assertInstanceOf(HeadNotFetched::class, $failure->getPrevious());
    }

    public function testATrackedBranchNamedPullDoesNotBlockTheFetchOfThePullRequestsHead(): void
    {
        $this->push('refs/heads/pull');
        $this->git($this->clone, 'fetch', '--quiet', 'origin');
        $head = $this->pushPullRequestHead();
        $reviews = $this->createMock(ChangeReviews::class);
        $reviews->expects(self::once())->method('start')->willReturn('round-1');

        $queued = new StartReviewAtHeadHandler($this->openPullRequests(), new NullLogger(), $this->review($reviews))($this->startAt($head));

        self::assertSame($head, $this->git($this->clone, 'rev-parse', 'refs/intakt/pull/7'));
        self::assertNotSame('', $this->git($this->clone, 'rev-parse', 'refs/remotes/origin/pull'));
        $this->removeSnapshot($queued->checkoutRoot);
    }

    public function testACleanMergeOfTheBaseKeepsItsKindWhenTheRemotesBaseMovesBetweenTheReadAndTheCheck(): void
    {
        $root = $this->git($this->author->path, 'rev-parse', 'HEAD');
        $this->author->commitFile('src/OnMain.php', "<?php\n");
        $onMain = $this->push('refs/heads/main');
        $this->author->checkoutNewBranch('feature');
        $this->git($this->author->path, 'reset', '--quiet', '--hard', $root);
        $this->author->commitFile('src/Feature.php', "<?php\n");
        $earlier = $this->git($this->author->path, 'rev-parse', 'HEAD');
        $this->git($this->author->path, '-c', 'user.name=Tester', '-c', 'user.email=test@localhost', '-c', 'commit.gpgsign=false', 'merge', '--quiet', '--no-edit', $onMain);
        $head = $this->push('refs/pull/7/head');
        $repository = LocalRepository::existingAt($this->clone, 'main');
        $fetch = new PullRequestHeadFetch(new NetworkGit(new MockClock(), new NullLogger()));
        $forge = new LocalGitForge($repository, new NameStatusParser(), fetch: $fetch);
        $change = $forge->changeAt(new ChangeId(self::PULL_REQUEST), new CommitId($head));
        $this->git($this->author->path, 'push', '--quiet', '--force', $this->remote, $root.':refs/heads/main');

        $fetch->fetchBase($repository, new ChangeId(self::PULL_REQUEST));

        self::assertSame(HeadMoveKind::CleanMergeOfBase, $forge->headMoveSince(new CommitId($earlier), $change)->kind);
    }

    public function testACleanMergeOfABaseCommitIsReadAsSuchWhenTheBaseAndTheHeadHaveTwoMergeBases(): void
    {
        $root = $this->git($this->clone, 'rev-parse', 'HEAD');
        $tree = $this->git($this->clone, 'rev-parse', 'HEAD^{tree}');
        // Dated so that git's pick of one merge base leaves out the merged commit, as the reviewer's history did.
        $merged = $this->commitTree($tree, '2022-01-01T00:00:00Z', $root);
        $shared = $this->commitTree($tree, '2023-01-01T00:00:00Z', $root);
        $earlier = $this->commitTree($tree, '2024-01-01T00:00:00Z', $shared);
        $base = $this->commitTree($tree, '2024-01-01T00:00:00Z', $shared, $merged);
        $head = $this->commitTree($tree, '2025-01-01T00:00:00Z', $earlier, $merged);
        $this->git($this->clone, 'update-ref', 'refs/heads/main', $base);
        $forge = new LocalGitForge(LocalRepository::existingAt($this->clone, 'main'), new NameStatusParser());

        $change = $forge->changeAt(new ChangeId('feature'), new CommitId($head));

        self::assertCount(2, explode("\n", $this->git($this->clone, 'merge-base', '--all', $base, $head)));
        self::assertSame(HeadMoveKind::CleanMergeOfBase, $forge->headMoveSince(new CommitId($earlier), $change)->kind);
    }

    public function testABaseUpdateTheFetchRejectsFromAShallowOriginIsAWaitAndNeverAStaleBase(): void
    {
        $stale = $this->git($this->clone, 'rev-parse', 'HEAD');
        $this->author->commitFile('src/OnMain.php', "<?php\n");
        $current = $this->push('refs/heads/main');
        // Git exits 0 from this fetch while it rejects the update with "shallow update not allowed", so the tracking ref would stay at the clone's first commit.
        $shallow = sys_get_temp_dir().'/intakt-shallow-'.bin2hex(random_bytes(6));
        $this->git(sys_get_temp_dir(), 'clone', '--quiet', '--bare', '--depth=1', 'file://'.$this->remote, $shallow);
        $this->git($this->clone, 'remote', 'set-url', 'origin', $shallow);
        $forge = new LocalGitForge(LocalRepository::existingAt($this->clone, 'main'), new NameStatusParser(), fetch: new PullRequestHeadFetch(new NetworkGit(new MockClock(), new NullLogger())));

        try {
            $change = $forge->changeAt(new ChangeId(self::PULL_REQUEST), new CommitId($stale));
        } catch (ForgeReadFailed $failure) {
            self::assertInstanceOf(HeadNotFetched::class, $failure->getPrevious());
            self::assertInstanceOf(BaseNotCurrent::class, $failure->getPrevious()->getPrevious());
            self::assertFileDoesNotExist($this->clone.'/.git/shallow', 'The clone must not turn shallow.');

            return;
        } finally {
            new Filesystem()->remove($shallow);
        }

        self::assertSame($current, $change->baseTip?->hash);
    }

    public function testAHeadTheRemoteDoesNotHoldIsAWaitForTheHeadAndStartsNoRound(): void
    {
        $this->pushPullRequestHead();
        $reviews = $this->createMock(ChangeReviews::class);
        $reviews->expects(self::never())->method('start');

        $failure = $this->failureOf(fn () => new StartReviewAtHeadHandler($this->openPullRequests(), new NullLogger(), $this->review($reviews))($this->startAt(str_repeat('a', 40))));

        self::assertInstanceOf(HeadNotFetched::class, $failure->getPrevious());
        self::assertNull($failure->getPrevious()->getPrevious());
    }

    public function testAFetchThatFailsIsAWaitForTheHeadWithTheFetchFailureAsItsCause(): void
    {
        $head = $this->pushPullRequestHead();
        new Filesystem()->remove($this->remote);
        $clock = new RecordingClock();

        $failure = $this->failureOf(fn () => new StartReviewAtHeadHandler($this->openPullRequests(), new NullLogger(), $this->review(self::createStub(ChangeReviews::class), $clock))($this->startAt($head)));

        self::assertInstanceOf(HeadNotFetched::class, $failure->getPrevious());
        self::assertInstanceOf(NetworkGitFailed::class, $failure->getPrevious()->getPrevious());
        // One attempt and no retry inside the tick, because the watcher tries the head again a minute later and a hanging origin must not hold the other pull requests.
        self::assertSame([], $clock->sleeps);
        self::assertStringContainsString('after 1 attempt:', $failure->getPrevious()->getPrevious()->getMessage());
    }

    public function testTheDiffUsesTheBaseTheFetchConfirmedWhenTheTrackingRefMovesRightAfterTheCheck(): void
    {
        $stale = $this->git($this->clone, 'rev-parse', 'HEAD');
        $this->author->commitFile('src/OnMain.php', "<?php\n");
        $current = $this->push('refs/heads/main');
        $head = $this->pushPullRequestHead();
        $real = $this->git(sys_get_temp_dir(), '--exec-path').'/git';
        $wrapper = sys_get_temp_dir().'/intakt-git-wrapper-'.bin2hex(random_bytes(6));
        mkdir($wrapper);
        // Forces the order: right after the check reads the tracking ref, a concurrent update moves it back to the stale commit, so any later read of the ref sees the stale base.
        file_put_contents($wrapper.'/git', sprintf("#!/bin/sh\ncase \"\$*\" in\n  *'rev-parse --verify --quiet --end-of-options refs/remotes/origin/main^{commit}') %1\$s \"\$@\"; s=\$?; %1\$s update-ref refs/remotes/origin/main %2\$s; exit \$s;;\nesac\nexec %1\$s \"\$@\"\n", escapeshellarg($real), $stale));
        chmod($wrapper.'/git', 0o700);
        $path = (string) getenv('PATH');
        putenv('PATH='.$wrapper.':'.$path);
        $forge = new LocalGitForge(LocalRepository::existingAt($this->clone, 'main'), new NameStatusParser(), fetch: new PullRequestHeadFetch(new NetworkGit(new MockClock(), new NullLogger())));

        try {
            $change = $forge->changeAt(new ChangeId(self::PULL_REQUEST), new CommitId($head));
        } finally {
            putenv('PATH='.$path);
            new Filesystem()->remove($wrapper);
        }

        self::assertSame($stale, $this->git($this->clone, 'rev-parse', 'refs/remotes/origin/main'), 'The wrapper must have moved the ref.');
        self::assertSame($current, $change->baseTip?->hash);
        self::assertStringNotContainsString('src/OnMain.php', $change->diff->patch);
    }

    public function testALocalBranchIsNeverFetched(): void
    {
        $head = $this->pushPullRequestHead();
        $start = new StartReviewAtHead(new StartReview('alpha', 'Add the thing.', new RequestedRound('7', null, new ChangeSource($this->clone, 'main'))), new CommitId($head));

        $failure = $this->failureOf(fn () => new StartReviewAtHeadHandler($this->openPullRequests(), new NullLogger(), $this->review(self::createStub(ChangeReviews::class)))($start));

        self::assertInstanceOf(HeadNotFetched::class, $failure->getPrevious());
        self::assertSame('', $this->git($this->clone, 'for-each-ref', 'refs/intakt/pull'));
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

    private function review(ChangeReviews $reviews, ?ClockInterface $clock = null): LocalChangeReview
    {
        $reviewer = new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10);
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn(new Panel([$reviewer], QuorumPolicy::All));

        // A mock clock, so the retries of a failing fetch do not sleep.
        return new LocalChangeReview($panels, $reviews, fetch: new PullRequestHeadFetch(new NetworkGit($clock ?? new MockClock(), new NullLogger())));
    }

    private function openPullRequests(): PullRequestStates
    {
        $pullRequests = self::createStub(PullRequestStates::class);
        $pullRequests->method('stateOf')->willReturn(BranchChangeState::Open);

        return $pullRequests;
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

    private function commitTree(string $tree, string $date, string ...$parents): string
    {
        $arguments = ['-c', 'user.name=Tester', '-c', 'user.email=test@localhost', 'commit-tree', $tree, '-m', $date];

        foreach ($parents as $parent) {
            $arguments[] = '-p';
            $arguments[] = $parent;
        }

        $process = new Process(['git', ...$arguments], $this->clone, ['GIT_AUTHOR_DATE' => $date, 'GIT_COMMITTER_DATE' => $date, 'GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GIT_INDEX_FILE' => false]);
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
