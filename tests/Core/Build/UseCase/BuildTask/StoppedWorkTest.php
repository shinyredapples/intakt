<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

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
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\HandBack\Contract\HandBackChecks;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(StoppedWork::class)]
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

        $stopped = $this->workOn(self::createStub(BuildCheckout::class), $branches)->pushedOf($this->request(), $this->limited('a bundle'));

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

        $stopped = $this->workOn($checkout, $branches)->pushedOf($this->request(), $this->limited('a bundle'));

        self::assertSame([self::PUSHED, false], [$stopped->pushedHead, $stopped->canBeHandedOn()]);
        self::assertSame(BuildJobOutcome::AT_A_LIMIT.', and its work could not be handed on: the remote is gone', $stopped->failure());
    }

    public function testWorkTheForgeDoesNotTakeIsNotHandedOnAndNamesNoPushedHead(): void
    {
        $branches = self::createStub(BranchPush::class);
        $branches->method('push')->willThrowException(new BranchNotPushed('the branch moved'));

        $stopped = $this->workOn(self::createStub(BuildCheckout::class), $branches)->pushedOf($this->request(), $this->limited('a bundle'));

        self::assertSame([null, false], [$stopped->pushedHead, $stopped->canBeHandedOn()]);
        self::assertSame(BuildJobOutcome::AT_A_LIMIT.', and its work could not be handed on: the branch moved', $stopped->failure());
    }

    public function testASessionWithoutACommitIsHandedOnAsItIs(): void
    {
        $stopped = $this->limited(null);

        self::assertSame($stopped, $this->workOn(self::createStub(BuildCheckout::class), self::createStub(BranchPush::class))->pushedOf($this->request(), $stopped));
    }

    #[Override]
    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-stopped-work-'.bin2hex(random_bytes(6));
    }

    #[Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function workOn(BuildCheckout $checkout, BranchPush $branches): StoppedWork
    {
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, self::CHECKED, 0));
        $checks->method('refusalOfText')->willReturn(null);
        $files = new HandBackFile($checkout, new Filesystem(), $this->folder);

        return new StoppedWork(new HandBackCheck($checkout, $checks, $files, new BuildChangeSize(new HardenedGit(), __DIR__.'/../../Fixtures/size-within-target.sh')), new PushStep($branches, $checkout), $checkout);
    }

    private function request(): BuildTaskRequest
    {
        return new BuildTaskRequest(
            'acme',
            42,
            'remote',
            'feat/42',
            $this->folder.'/clone',
            'image',
            mustContain: self::CHECKED,
        );
    }

    private function limited(?string $bundle): BuildJobOutcome
    {
        return new BuildJobOutcome(null === $bundle ? BuildVerdict::NoCommits : BuildVerdict::NoPullRequestText, $bundle)->limitedBy(new AccountLimit(null, ''));
    }
}
