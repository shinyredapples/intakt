<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\PushBranch;

use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\BranchPushRequest;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\Git\Contract\RefusedPush;
use Intakt\Core\Git\Domain\CommitObject;
use Intakt\Core\Git\UseCase\PushBranch\BranchGit;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\PushBranch;
use Intakt\Core\Git\UseCase\PushBranch\PushRecords;
use Intakt\Core\Git\UseCase\PushBranch\SignedCommits;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ProposedChange;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

// The push leased on the remote tip it read, because a branch that moves or goes between that read and git push must not be overwritten or recreated.
#[CoversClass(PushBranch::class)]
#[CoversClass(BranchGit::class)]
#[UsesClass(PushRecords::class)]
#[UsesClass(GuardedRun::class)]
#[UsesClass(SignedCommits::class)]
#[UsesClass(SigningKey::class)]
#[UsesClass(CommitObject::class)]
#[UsesClass(BranchPushRequest::class)]
#[UsesClass(PushedBranch::class)]
#[UsesClass(RefusedPush::class)]
#[UsesClass(BranchNotPushed::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(AcceptedHandBack::class)]
#[UsesClass(ChangeText::class)]
#[UsesClass(ProposedChange::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(TemporaryRepository::class)]
final class PushBranchLeaseTest extends TestCase
{
    private PushScenario $scenario;

    public function testABranchDeletedAfterItsTipWasReadIsNotRecreatedByThePush(): void
    {
        $push = $this->scenario->push();
        $first = $this->branchOf($push->push($this->scenario->request()));
        $next = $this->scenario->commitOnTheBranch('d.txt', "four\n");
        $this->scenario->changes->checking = fn () => $this->scenario->deleteRemoteBranch();

        $outcome = $push->push($this->scenario->request($first->head, $next));

        self::assertInstanceOf(RefusedPush::class, $outcome);
        self::assertNull($this->scenario->remoteTip());
    }

    public function testAHeadCheckedOnABaseThatIsGoneFromTheRemoteIsRefusedAndTheBranchIsNotRecreated(): void
    {
        $push = $this->scenario->push();
        $first = $this->branchOf($push->push($this->scenario->request()));
        $next = $this->scenario->commitOnTheBranch('d.txt', "four\n");
        $this->scenario->deleteRemoteBranch();

        $this->expectExceptionObject(BranchNotPushed::because('the remote branch '.PushScenario::BRANCH.' moved since the hand-back was checked'));

        try {
            (void) $push->push($this->scenario->request($first->head, $next));
        } finally {
            self::assertNull($this->scenario->remoteTip());
        }
    }

    public function testAHeadOnTopOfThePushedOneIsPushedWhenTheBranchStaysPut(): void
    {
        $push = $this->scenario->push();
        $first = $this->branchOf($push->push($this->scenario->request()));
        $next = $this->scenario->commitOnTheBranch('d.txt', "four\n");

        $second = $this->branchOf($push->push($this->scenario->request($first->head, $next)));

        self::assertSame($second->head, $this->scenario->remoteTip());
        self::assertNotSame($first->head, $second->head);
    }

    public function testAHeadThatDoesNotBuildOnTheRemoteBranchAtTheCheckedBaseIsRefused(): void
    {
        $mainsOwn = $this->scenario->repository->commitFile('d.txt', "main's own d\n");
        $this->scenario->pushToTheBranch($mainsOwn);

        $this->expectExceptionObject(BranchNotPushed::because('the new head of '.PushScenario::BRANCH.' does not build on the remote branch, so pushing it would drop the branch\'s commits'));

        (void) $this->scenario->push()->push($this->scenario->request($mainsOwn));
    }

    public function testAHeadThatDoesNotBuildOnTheRemoteBranchIsNeitherRecordedNorPushed(): void
    {
        $mainsOwn = $this->scenario->repository->commitFile('d.txt', "main's own d\n");
        $this->scenario->pushToTheBranch($mainsOwn);

        $this->refusedPushOf($this->scenario->request($mainsOwn));

        self::assertSame($mainsOwn, $this->scenario->remoteTip());
        self::assertSame([], $this->scenario->ledger->kinds());
    }

    protected function setUp(): void
    {
        $this->scenario = new PushScenario();
    }

    protected function tearDown(): void
    {
        $this->scenario->remove();
    }

    private function refusedPushOf(BranchPushRequest $request): void
    {
        try {
            (void) $this->scenario->push()->push($request);
        } catch (BranchNotPushed) {
            return;
        }

        self::fail('The push must refuse a head that would drop the commits of the remote branch.');
    }

    private function branchOf(PushedBranch|MainConflicts|RefusedPush $outcome): PushedBranch
    {
        self::assertInstanceOf(PushedBranch::class, $outcome);

        return $outcome;
    }
}
