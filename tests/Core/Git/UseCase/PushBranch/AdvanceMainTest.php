<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\PushBranch;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\UnsignedCommitRefused;
use Intakt\Core\Git\Domain\CommitObject;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\AdvanceMain;
use Intakt\Core\Git\UseCase\PushBranch\BranchGit;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\MergeMainIntoBranch;
use Intakt\Core\Git\UseCase\PushBranch\SignedCommits;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

// Real git on a bare remote, because only the remote's own main shows what a landing moved, how often, and that git itself verifies its signature (test_fixpass_git.py).
#[CoversClass(AdvanceMain::class)]
#[CoversClass(MainStanding::class)]
#[UsesClass(BranchGit::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(BranchNotPushed::class)]
#[UsesClass(CommitObject::class)]
#[UsesClass(GuardedRun::class)]
#[UsesClass(MergeMainIntoBranch::class)]
#[UsesClass(Mirrors::class)]
#[UsesClass(PreparedMerge::class)]
#[UsesClass(SignedCommits::class)]
#[UsesClass(SigningKey::class)]
#[UsesClass(UnsignedCommitRefused::class)]
final class AdvanceMainTest extends TestCase
{
    private MergeScenario $scenario;

    public function testMainMovesToExactlyTheSignedHeadAndGitVerifiesItsSignature(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $updates = $this->scenario->updatesOf('main');

        self::assertSame(MainStanding::Landed, $this->advance($landing));
        self::assertSame($landing->head, $this->scenario->tipOf('main'));
        self::assertSame($updates + 1, $this->scenario->updatesOf('main'));
        self::assertStringContainsString('Good "git" signature for orchestrator', $this->scenario->verifiedSignatureOf('main'));
    }

    public function testAPushToMainBetweenTheCheckAndThePushFailsTheLanding(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $other = $this->scenario->branch('other', 'd.txt', "four\n");
        $this->scenario->moveDuringThePush('main', $other);

        self::assertSame(MainStanding::Moved, $this->advance($landing));
        self::assertSame($other, $this->scenario->tipOf('main'));
    }

    // An ancestor of the head on purpose, because a fast-forward check alone would let the push through.
    public function testMainMovedForwardToAnAncestorOfTheHeadBetweenTheCheckAndThePushFailsTheLanding(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $ancestor = $this->scenario->parentsOf($landing->head)[0];
        $this->scenario->moveDuringThePush('main', $ancestor);

        self::assertSame(MainStanding::Moved, $this->advance($landing));
        self::assertSame($ancestor, $this->scenario->tipOf('main'));
    }

    // At exactly the head on purpose, because git then reports the ref as up to date and exits with 0 although this push moved nothing.
    public function testMainThatSomebodyElseMovedToTheHeadBetweenTheCheckAndThePushIsNotThisLanding(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->moveDuringThePush('main', $landing->head);

        self::assertSame(MainStanding::Moved, $this->advance($landing));
        self::assertSame($landing->head, $this->scenario->tipOf('main'));
    }

    public function testARejectedPushToAMainThatHoldsTheHeadBelowALaterCommitIsNotThisLanding(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $later = $this->aCommitOnTopOfTheTaskBranch();
        $this->scenario->moveDuringThePush('main', $later);

        self::assertSame(MainStanding::Moved, $this->advance($landing));
        self::assertSame($later, $this->scenario->tipOf('main'));
    }

    // Moved again after the read-back's fetch, because the mirror then lacks main's newest commit although main was read.
    public function testARejectedPushToAMainThatMovesAgainAfterTheReadBacksFetchIsMovedAndNotRefused(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $first = $this->scenario->branch('other', 'd.txt', "four\n");
        $second = $this->scenario->commitOn('other', 'e.txt', "five\n");
        $this->scenario->moveDuringThePushAndAfterTheNextFetch('main', $first, $second);

        self::assertSame(MainStanding::Moved, $this->advance($landing));
        self::assertSame($second, $this->scenario->tipOf('main'));
    }

    public function testATaskBranchThatAdvancedAfterTheApprovalIsRefusedAndMainStays(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->commitOn('task', 'd.txt', "four\n");

        self::assertSame(MainStanding::BranchMoved, $this->advance($landing));
        self::assertSame($landing->main, $this->scenario->tipOf('main'));
    }

    public function testATaskBranchThatIsGoneIsRefusedAndMainStays(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();

        self::assertSame(MainStanding::BranchMoved, $this->advance($this->scenario->request('gone', $landing->head)));
        self::assertSame($landing->main, $this->scenario->tipOf('main'));
    }

    // During the fetch on purpose, because the fetch then still brings the recorded head along as an ancestor of the new tip.
    public function testATaskBranchThatAdvancesDuringTheFetchIsRefusedAndMainStays(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->moveDuringTheFetch('task', $this->aCommitOnTopOfTheTaskBranch());

        self::assertSame(MainStanding::BranchMoved, $this->advance($landing));
        self::assertSame($landing->main, $this->scenario->tipOf('main'));
    }

    // Between the last look at the branch and the push, because no push to main can lease another branch: the recorded head lands and the newer commit does not.
    public function testATaskBranchThatAdvancesDuringThePushLandsOnlyTheRecordedHead(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $later = $this->aCommitOnTopOfTheTaskBranch();
        $this->scenario->moveDuringThePush('task', $later);

        self::assertSame(MainStanding::Landed, $this->advance($landing));
        self::assertSame($landing->head, $this->scenario->tipOf('main'));
        self::assertSame($later, $this->scenario->tipOf('task'));
    }

    public function testMainThatMovedBeforeTheLandingIsNotPushedTo(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $later = $this->scenario->commitOn('main', 'd.txt', "four\n");

        self::assertSame(MainStanding::Moved, $this->advance($landing));
        self::assertSame($later, $this->scenario->tipOf('main'));
    }

    public function testAHeadThatIsNotAFastForwardOfMainIsRefusedAndMainStays(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $main = $this->scenario->commitOn('main', 'c.txt', "three\n");

        self::assertSame(MainStanding::NotFastForward, $this->advance($this->scenario->request('task', $head)));
        self::assertSame($main, $this->scenario->tipOf('main'));
    }

    public function testAHeadWithAnUnsignedCommitIsRefusedAndMainStays(): void
    {
        $main = $this->scenario->tipOf('main');
        $this->scenario->branch('task', 'b.txt', "two\n");
        $head = $this->scenario->unsignedCommitOn('task', 'c.txt', "three\n");

        self::assertSame(MainStanding::Unsigned, $this->advance($this->scenario->request('task', $head)));
        self::assertSame($main, $this->scenario->tipOf('main'));
    }

    // The tip is signed on purpose, because a check of the tip alone would let the commit below it onto main.
    public function testASignedHeadAboveAnUnsignedCommitIsRefusedAndMainStays(): void
    {
        $main = $this->scenario->tipOf('main');
        $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->unsignedCommitOn('task', 'c.txt', "three\n");
        $head = $this->scenario->commitOn('task', 'd.txt', "four\n");

        self::assertStringContainsString('Good "git" signature for orchestrator', $this->scenario->verifiedSignatureOf('task'));
        self::assertSame(MainStanding::Unsigned, $this->advance($this->scenario->request('task', $head)));
        self::assertSame($main, $this->scenario->tipOf('main'));
    }

    public function testAPushTheRemoteRejectsIsADefinitiveRefusal(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->rejectPushes();

        self::assertSame(MainStanding::PushRefused, $this->advance($landing));
        self::assertSame($landing->main, $this->scenario->tipOf('main'));
    }

    // Not refused, because main may have moved and nobody could look.
    public function testARejectedPushWhoseReadBackFailsIsUnsettled(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->rejectPushes();
        $this->scenario->failReadsAfterThePush();

        self::assertSame(MainStanding::Unsettled, $this->advance($landing));
        self::assertSame($landing->main, $this->scenario->tipOf('main'));
    }

    // Up to date on purpose, because git's answer tells where main was before the read and not where it is now.
    public function testAnUpToDatePushWhoseReadBackFailsIsUnsettled(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->moveDuringThePushAndFailTheReadsAfterIt('main', $landing->head);

        self::assertSame(MainStanding::Unsettled, $this->advance($landing));
        self::assertSame($landing->head, $this->scenario->tipOf('main'));
    }

    public function testAPushWhoseResponseWasLostCountsOnceMainIsReadBackAtTheHead(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->loseTheAnswerOfThePush();

        self::assertSame(MainStanding::Landed, $this->advance($landing));
        self::assertSame($landing->head, $this->scenario->tipOf('main'));
    }

    // Unsettled although the remote saw nothing, because from here that looks the same as an answer still on its way.
    public function testAPushThatFailedWithoutAnAnswerWhileMainStaysIsUnsettled(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->failThePushWithoutAnAnswer();

        self::assertSame(MainStanding::Unsettled, $this->advance($landing));
        self::assertSame($landing->main, $this->scenario->tipOf('main'));
    }

    public function testALandingWhoseReadBackFailsIsUnsettledUntilMainCanBeRead(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->failReadsAfterThePush();

        self::assertSame(MainStanding::Unsettled, $this->advance($landing));
        self::assertSame($landing->head, $this->scenario->tipOf('main'));

        $this->scenario->letReadsWorkAgain();

        self::assertSame(MainStanding::Landed, $this->standing($landing));
    }

    public function testMainThatMovedOnAfterTheLandingStillHoldsIt(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        self::assertSame(MainStanding::Landed, $this->advance($landing));
        $this->scenario->followMainOnTheRemote();
        $this->scenario->commitOn('main', 'd.txt', "four\n");

        self::assertSame(MainStanding::Landed, $this->standing($landing));
    }

    public function testMainThatStillHoldsTheRecordedCommitIsUnsettled(): void
    {
        self::assertSame(MainStanding::Unsettled, $this->standing($this->aSignedHeadThatHoldsMain()));
    }

    public function testMainThatMovedWithoutTheHeadCanNoLongerTakeIt(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->commitOn('main', 'd.txt', "four\n");

        self::assertSame(MainStanding::Moved, $this->standing($landing));
    }

    public function testMainThatMovesOnAfterTheFetchStillHoldsTheHeadBelowTheCommitThatWasRead(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->move('main', $this->aCommitOnTopOfTheTaskBranch());
        $latest = $this->scenario->commitOn('later', 'e.txt', "five\n");
        $this->scenario->moveAfterTheFetch('main', $latest);

        self::assertSame(MainStanding::Landed, $this->standing($landing));
        self::assertSame($latest, $this->scenario->tipOf('main'));
    }

    public function testMainThatMovesOnAfterTheFetchWithoutTheHeadCanNoLongerTakeIt(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->fetchIntoTheMirror('task');
        $this->scenario->move('main', $this->scenario->branch('other', 'd.txt', "four\n"));
        $latest = $this->scenario->commitOn('other', 'e.txt', "five\n");
        $this->scenario->moveAfterTheFetch('main', $latest);

        self::assertSame(MainStanding::Moved, $this->standing($landing));
        self::assertSame($latest, $this->scenario->tipOf('main'));
    }

    // Rewritten before the fetch and with a head the mirror lacks too, because a missing head alone would read as a main that moved.
    public function testMainWhoseReadCommitTheFetchNoLongerBringsCannotBeRead(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->move('main', $this->scenario->branch('other', 'd.txt', "four\n"));
        $this->scenario->moveDuringTheFetch('main', $landing->main);

        $this->expectException(BranchNotPushed::class);

        $this->standing($landing);
    }

    // An unknown commit on purpose, because a mirror cloned again holds no head that never reached the remote.
    public function testAHeadTheMirrorDoesNotHoldIsNotOnMain(): void
    {
        $landing = $this->scenario->request('task', str_repeat('1', 40));
        $this->scenario->commitOn('main', 'd.txt', "four\n");

        self::assertSame(MainStanding::Moved, $this->standing($landing));
    }

    public function testAMainBranchNameGitRefusesRunsNoPush(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();

        $this->expectException(BranchNotPushed::class);

        $this->advance(new BranchMerge($landing->project, $landing->branch, $landing->head, 'main..x', $landing->main));
    }

    public function testAMirrorThatRewritesTheRemotesAddressIsNeverPushedFrom(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->rewriteTheRemoteInTheMirror();

        try {
            self::fail('A rewritten remote was pushed to: '.$this->advance($landing)->value);
        } catch (BranchNotPushed $refused) {
            self::assertStringContainsString('rewrites the remote\'s address', $refused->getMessage());
        }

        self::assertSame($landing->main, $this->scenario->tipOf('main'));
    }

    public function testAMirrorThatRewritesTheRemotesAddressTellsNothingAboutMain(): void
    {
        $landing = $this->aSignedHeadThatHoldsMain();
        $this->scenario->rewriteTheRemoteInTheMirror();

        $this->expectException(BranchNotPushed::class);
        $this->expectExceptionMessageIsOrContains('rewrites the remote\'s address');

        $this->standing($landing);
    }

    protected function setUp(): void
    {
        $this->scenario = new MergeScenario();
    }

    protected function tearDown(): void
    {
        $this->scenario->remove();
    }

    private function aSignedHeadThatHoldsMain(): BranchMerge
    {
        $this->scenario->branch('task', 'b.txt', "two\n");

        // A second commit, so the head has an ancestor of its own that main can move to.
        return $this->scenario->request('task', $this->scenario->commitOn('task', 'c.txt', "three\n"));
    }

    // On a branch of its own, so the remote knows the commit while the task branch still ends at the recorded head.
    private function aCommitOnTopOfTheTaskBranch(): string
    {
        $this->scenario->work->checkout('task');
        $this->scenario->work->checkoutNewBranch('later');

        return $this->scenario->commitOn('later', 'd.txt', "four\n");
    }

    private function advance(BranchMerge $landing): MainStanding
    {
        return $this->scenario->advances()->advance($landing, $this->scenario->remote);
    }

    private function standing(BranchMerge $landing): MainStanding
    {
        return $this->scenario->advances()->standingOf($landing, $this->scenario->remote);
    }
}
