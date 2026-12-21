<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\PushBranch;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\RemoteWrite;
use Intakt\Core\Git\Domain\CommitObject;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\BranchGit;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\MergeMainIntoBranch;
use Intakt\Core\Git\UseCase\PushBranch\PushLockName;
use Intakt\Core\Git\UseCase\PushBranch\SignedCommits;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MergeMainIntoBranch::class)]
#[CoversClass(BranchGit::class)]
#[CoversClass(SignedCommits::class)]
#[CoversClass(PreparedMerge::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(BranchNotPushed::class)]
#[UsesClass(MainConflicts::class)]
#[UsesClass(Paths::class)]
#[UsesClass(CommitObject::class)]
#[UsesClass(Mirrors::class)]
#[UsesClass(GuardedRun::class)]
#[UsesClass(PushLockName::class)]
#[UsesClass(SigningKey::class)]
final class MergeMainIntoBranchTest extends TestCase
{
    private MergeScenario $scenario;

    public function testAHeadThatAlreadyHoldsMainNeedsNoMergeAndNoPush(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");

        $prepared = $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote);
        self::assertInstanceOf(PreparedMerge::class, $prepared);
        $this->scenario->merges()->publish($prepared, $this->scenario->remote);

        self::assertFalse($prepared->isNeeded());
        self::assertSame($head, $this->scenario->tipOf('task'));
    }

    public function testACleanMergePushesASignedMergeWithTheApprovedHeadAsFirstParent(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $main = $this->scenario->commitOn('main', 'c.txt', "three\n");

        $prepared = $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote);
        self::assertInstanceOf(PreparedMerge::class, $prepared);
        $this->scenario->merges()->publish($prepared, $this->scenario->remote);

        self::assertSame($prepared->merged, $this->scenario->tipOf('task'));
        self::assertSame([$head, $main], $this->scenario->parentsOf($prepared->merged));
        self::assertSame("two\n", $this->scenario->fileAt($prepared->merged, 'b.txt'));
        self::assertSame("three\n", $this->scenario->fileAt($prepared->merged, 'c.txt'));
        self::assertStringContainsString("\ngpgsig -----BEGIN SSH SIGNATURE-----", $this->scenario->signatureOf($prepared->merged));
    }

    public function testAMergePublishedTwiceIsPushedOnce(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $prepared = $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote);
        self::assertInstanceOf(PreparedMerge::class, $prepared);

        $this->scenario->merges()->publish($prepared, $this->scenario->remote);
        $this->scenario->merges()->publish($prepared, $this->scenario->remote);

        self::assertSame($prepared->merged, $this->scenario->tipOf('task'));
    }

    public function testAConflictWithMainNamesThePathsAndPushesNothing(): void
    {
        $head = $this->scenario->branch('task', 'a.txt', "branch\n");
        $this->scenario->commitOn('main', 'a.txt', "main\n");

        $conflicts = $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote);

        self::assertInstanceOf(MainConflicts::class, $conflicts);
        self::assertSame(['a.txt'], iterator_to_array($conflicts->paths));
        self::assertSame($head, $this->scenario->tipOf('task'));
    }

    public function testABranchThatMovedForwardSinceTheReadIsNotMerged(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $later = $this->scenario->commitOn('task', 'd.txt', "four\n");

        $refused = $this->refusalOf(fn (): PreparedMerge|MainConflicts => $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote));

        self::assertStringContainsString('the remote branch task is not at the head the landing read', $refused->getMessage());
        self::assertSame($later, $this->scenario->tipOf('task'));
    }

    // test_fixpass_git.py: a fast-forward check alone would accept main moved forward onto the branch's own history.
    public function testMainMovedForwardToAnAncestorOfTheHeadSinceTheReadIsNotMerged(): void
    {
        $first = $this->scenario->branch('task', 'b.txt', "two\n");
        $head = $this->scenario->commitOn('task', 'c.txt', "three\n");
        $read = $this->scenario->tipOf('main');
        $this->scenario->move('main', $first);

        $refused = $this->refusalOf(fn (): PreparedMerge|MainConflicts => $this->scenario->merges()->prepare($this->scenario->request('task', $head, $read), $this->scenario->remote));

        self::assertStringContainsString('the remote main main is not at the commit the landing read', $refused->getMessage());
        self::assertSame($head, $this->scenario->tipOf('task'));
    }

    // The fetch brings the newer main, which still holds the read commit, so only the remote's tip shows the move.
    public function testMainMovedForwardDuringTheFetchIsNotMerged(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $read = $this->scenario->tipOf('main');
        $later = $this->scenario->branch('next', 'c.txt', "three\n");
        $this->scenario->moveDuringTheFetch('main', $later);

        $refused = $this->refusalOf(fn (): PreparedMerge|MainConflicts => $this->scenario->merges()->prepare($this->scenario->request('task', $head, $read), $this->scenario->remote));

        self::assertStringContainsString('the remote main main is not at the commit the landing read', $refused->getMessage());
        self::assertSame($head, $this->scenario->tipOf('task'));
    }

    public function testABranchMovedForwardDuringTheFetchIsNotMerged(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $later = $this->scenario->commitOn('task', 'd.txt', "four\n");
        $this->scenario->move('task', $head);
        $this->scenario->moveDuringTheFetch('task', $later);

        $refused = $this->refusalOf(fn (): PreparedMerge|MainConflicts => $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote));

        self::assertStringContainsString('the remote branch task is not at the head the landing read', $refused->getMessage());
        self::assertSame($later, $this->scenario->tipOf('task'));
    }

    public function testAPushWhoseReadBackFailsLeavesTheWriteUncertain(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $prepared = $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote);
        self::assertInstanceOf(PreparedMerge::class, $prepared);
        $this->scenario->failReadsAfterThePush();

        $refused = $this->refusalOf(fn () => $this->scenario->merges()->publish($prepared, $this->scenario->remote));

        self::assertSame(RemoteWrite::Unknown, $refused->write);
        self::assertSame($prepared->merged, $this->scenario->tipOf('task'));
    }

    public function testAPushToTheBranchBetweenTheMergeAndItsPublicationIsNeverOverwritten(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $prepared = $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote);
        self::assertInstanceOf(PreparedMerge::class, $prepared);
        $later = $this->scenario->commitOn('task', 'd.txt', "four\n");

        $refused = $this->refusalOf(fn () => $this->scenario->merges()->publish($prepared, $this->scenario->remote));

        self::assertStringContainsString('the remote branch task moved since the merge was prepared', $refused->getMessage());
        self::assertSame(RemoteWrite::None, $refused->write);
        self::assertSame($later, $this->scenario->tipOf('task'));
    }

    public function testAMergedCommitThatDoesNotBuildOnTheHeadIsNeverPushed(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $other = $this->scenario->branch('other', 'c.txt', "three\n");
        // Both fetched into the mirror, so the refusal is about the ancestry and not a missing commit.
        self::assertInstanceOf(PreparedMerge::class, $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote));
        self::assertInstanceOf(PreparedMerge::class, $this->scenario->merges()->prepare($this->scenario->request('other', $other), $this->scenario->remote));

        $refused = $this->refusalOf(fn () => $this->scenario->merges()->publish(new PreparedMerge(MergeScenario::PROJECT, 'task', $head, $other), $this->scenario->remote));

        self::assertStringContainsString('does not build on the head of task', $refused->getMessage());
        self::assertSame($head, $this->scenario->tipOf('task'));
    }

    public function testAPublicationWhileAnotherPushOfTheBranchRunsPushesNothing(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $prepared = $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote);
        self::assertInstanceOf(PreparedMerge::class, $prepared);
        $held = $this->scenario->locks->createLock(PushLockName::of(MergeScenario::PROJECT, 'task'));
        $held->acquire();

        $refused = $this->refusalOf(fn () => $this->scenario->merges()->publish($prepared, $this->scenario->remote));

        self::assertStringContainsString('another push of this branch is running', $refused->getMessage());
        self::assertSame($head, $this->scenario->tipOf('task'));
    }

    public function testABranchNameGitRefusesIsNotMerged(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");

        $refused = $this->refusalOf(fn (): PreparedMerge|MainConflicts => $this->scenario->merges()->prepare($this->scenario->request('task..x', $head), $this->scenario->remote));

        self::assertStringContainsString('git check-ref-format failed', $refused->getMessage());
    }

    protected function setUp(): void
    {
        $this->scenario = new MergeScenario();
    }

    protected function tearDown(): void
    {
        $this->scenario->remove();
    }

    private function refusalOf(callable $call): BranchNotPushed
    {
        try {
            $call();
        } catch (BranchNotPushed $refused) {
            return $refused;
        }

        self::fail('The merge was not refused.');
    }
}
