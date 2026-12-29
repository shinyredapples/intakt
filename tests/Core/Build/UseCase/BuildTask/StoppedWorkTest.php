<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\UseCase\BuildTask\AttemptedHead;
use Intakt\Core\Build\UseCase\BuildTask\BuildChangeSize;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\HandBackCheck;
use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\BuildTask\PushStep;
use Intakt\Core\Build\UseCase\BuildTask\StoppedWork;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BranchPushRequest;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\Git\Contract\PushedHeadClaim;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\HandBack\Contract\HandBackChecks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(StoppedWork::class)]
#[CoversClass(AttemptedHead::class)]
#[UsesClass(HandBackCheck::class)]
#[UsesClass(HandBackFile::class)]
#[UsesClass(PushStep::class)]
#[UsesClass(BuildChangeSize::class)]
#[UsesClass(BuildTaskRequest::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(AccountLimit::class)]
#[UsesClass(BuildCheckoutFailed::class)]
#[UsesClass(HardenedGit::class)]
final class StoppedWorkTest extends TestCase
{
    private const string CHECKED = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string PUSHED = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $folder;

    public function testWorkThatIsPushedIsAskedForNoMergeTheReworkHasNotMadeYet(): void
    {
        $asked = null;
        $branches = self::createStub(BranchPush::class);
        $branches->method('push')->willReturnCallback(static function (BranchPushRequest $request) use (&$asked): PushedBranch {
            $asked = $request;

            return new PushedBranch(self::PUSHED, 'refs/heads/main', 0);
        });

        $stopped = $this->pushedTo($branches);

        self::assertSame([self::PUSHED, true], [$stopped->pushedHead, $stopped->canBeHandedOn()]);
        self::assertInstanceOf(BranchPushRequest::class, $asked);
        self::assertNull($asked->mustContain);
    }

    public function testWorkThatIsPushedButCannotReachTheCloneIsNotHandedOnAndKeepsItsPushedHead(): void
    {
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('refreshMirror')->willThrowException(BuildCheckoutFailed::because(new RuntimeException('the remote is gone')));
        $branches = self::createStub(BranchPush::class);
        $branches->method('push')->willReturn(new PushedBranch(self::PUSHED, 'refs/heads/main', 0));

        $stopped = $this->pushedTo($branches, $checkout);

        self::assertSame([self::PUSHED, false, false], [$stopped->pushedHead, $stopped->canBeHandedOn(), $stopped->pushUnconfirmed]);
        self::assertSame(BuildJobOutcome::AT_A_LIMIT.', and its work could not be handed on: the remote is gone', $stopped->failure());
    }

    public function testWorkTheForgeDoesNotTakeIsNotHandedOnAndNamesNoPushedHead(): void
    {
        $branches = self::createStub(BranchPush::class);
        $branches->method('push')->willThrowException(new BranchNotPushed('the branch moved'));

        $stopped = $this->pushedTo($branches);

        self::assertSame([null, false, true], [$stopped->pushedHead, $stopped->canBeHandedOn(), $stopped->pushUnconfirmed]);
        self::assertSame(BuildJobOutcome::AT_A_LIMIT.', and its work could not be handed on: the branch moved', $stopped->failure());
    }

    public function testAPushThatFailedAfterItsHeadWasClaimedNamesThatHeadAsUnconfirmed(): void
    {
        $stopped = $this->pushedTo($this->claimingThenFailing());

        self::assertSame([null, true, self::PUSHED], [$stopped->pushedHead, $stopped->pushUnconfirmed, $stopped->unconfirmedHead]);
    }

    public function testAPushThatFailedBeforeItsHeadWasClaimedNamesNoUnconfirmedHead(): void
    {
        $branches = self::createStub(BranchPush::class);
        $branches->method('push')->willThrowException(new BranchNotPushed('another push of this branch is running'));

        $stopped = $this->pushedTo($branches);

        self::assertSame([true, null], [$stopped->pushUnconfirmed, $stopped->unconfirmedHead]);
    }

    public function testTheClaimOfAReworkStillTakesEachHeadBeforeItIsPushed(): void
    {
        $claim = $this->createMock(PushedHeadClaim::class);
        $claim->expects($this->once())->method('claim')->with(self::PUSHED);

        $stopped = $this->pushedTo($this->claimingThenFailing(), claim: $claim);

        self::assertSame(self::PUSHED, $stopped->unconfirmedHead);
    }

    public function testAHeadTheClaimOfAReworkRefusesIsNoUnconfirmedHead(): void
    {
        $claim = self::createStub(PushedHeadClaim::class);
        $claim->method('claim')->willThrowException(new BranchNotPushed('another rework run holds the new head'));

        $stopped = $this->pushedTo($this->claimingThenFailing(), claim: $claim);

        self::assertSame([true, null], [$stopped->pushUnconfirmed, $stopped->unconfirmedHead]);
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-stopped-work-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    // The order of the real push, because one the ledger did not record fails only after the claim.
    private function claimingThenFailing(): BranchPush
    {
        $branches = self::createStub(BranchPush::class);
        $branches->method('push')->willReturnCallback(static function (BranchPushRequest $request): never {
            $request->headClaim?->claim(self::PUSHED);

            throw new BranchNotPushed('the ledger did not record "branch_pushed"');
        });

        return $branches;
    }

    private function pushedTo(BranchPush $branches, ?BuildCheckout $checkout = null, ?PushedHeadClaim $claim = null): BuildJobOutcome
    {
        $checkout ??= self::createStub(BuildCheckout::class);
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, self::CHECKED, 0));
        $files = new HandBackFile($checkout, new Filesystem(), $this->folder);
        $work = new StoppedWork(new HandBackCheck($checkout, $checks, $files, new BuildChangeSize(new HardenedGit(), __DIR__.'/../../Fixtures/size-within-target.sh')), new PushStep($branches, $checkout), $checkout);

        return $work->pushedOf(
            new BuildTaskRequest(
                'acme',
                42,
                'remote',
                'feat/42',
                $this->folder.'/clone',
                'image',
                mustContain: self::CHECKED,
                headClaim: $claim,
            ),
            new BuildJobOutcome(BuildVerdict::NoPullRequestText, 'a bundle')->limitedBy(new AccountLimit(null, '')),
        );
    }
}
