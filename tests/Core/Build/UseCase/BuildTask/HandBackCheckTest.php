<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Domain\BuildRemainder;
use Intakt\Core\Build\UseCase\BuildTask\BuildChangeSize;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Build\UseCase\BuildTask\HandBackCheck;
use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\ObjectIdMalformed;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\HandBack\Contract\HandBack;
use Intakt\Core\HandBack\Contract\HandBackChecks;
use Intakt\Core\HandBack\Contract\HandBackNotChecked;
use Intakt\Core\HandBack\Contract\HandBackRefusal;
use Intakt\Core\HandBack\Contract\RefusedHandBack;
use Intakt\Tests\Core\HandBack\BuildHistory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(HandBackCheck::class)]
#[CoversClass(BuildChangeSize::class)]
#[UsesClass(HandBackFile::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(BranchHead::class)]
#[UsesClass(ObjectIdMalformed::class)]
#[UsesClass(AcceptedHandBack::class)]
#[UsesClass(RefusedHandBack::class)]
#[UsesClass(HandBackRefusal::class)]
#[UsesClass(HandBackNotChecked::class)]
#[UsesClass(BuildRemainder::class)]
#[UsesClass(BuildTaskRequest::class)]
#[UsesClass(EndedStep::class)]
#[UsesClass(HardenedGit::class)]
final class HandBackCheckTest extends TestCase
{
    private const string PRECHECK = __DIR__.'/../../../../../docker/job/precheck.sh';

    private string $folder = '';

    private ?BuildHistory $history = null;

    public function testAHeadThatIsNoObjectIdIsTheFailureOfTheStep(): void
    {
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, 'not-an-id', 1));

        self::assertSame('"not-an-id" is no object id', $this->check($checks)->check($this->request(), $this->built()));
    }

    public function testABareInvalidArgumentExceptionFromTheChecksPassesThrough(): void
    {
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willThrowException(new InvalidArgumentException('a bug in the checks'));

        $this->expectExceptionObject(new InvalidArgumentException('a bug in the checks'));

        $this->check($checks)->check($this->request(), $this->built());
    }

    public function testTheMergeOfMainIsAskedForOnlyWhenTheRequestAuthorizesIt(): void
    {
        $asked = [];

        foreach ([false, true] as $mergeMain) {
            $checks = self::createMock(HandBackChecks::class);
            $checks->expects(self::once())->method('check')->willReturnCallback(static function (HandBack $handBack) use (&$asked): AcceptedHandBack {
                $asked[] = $handBack->mergeOfMainAsked;

                return new AcceptedHandBack(null, 'not-an-id', 1);
            });

            $this->check($checks)->check(new BuildTaskRequest('acme', 7, 'remote', 'task-7', '/clone', 'image', mergeMain: $mergeMain), $this->built());
        }

        self::assertSame([false, true], $asked);
    }

    public function testARefusedRemainderFailsTheChecksWithItsFixedReasonAndTheCloneNeverTakesTheHead(): void
    {
        $scanned = [];
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, str_repeat('a', 40), 0));
        $checks->method('refusalOfRemainder')->willReturnCallback(static function (HandBack $handBack, string $remainder) use (&$scanned): HandBackRefusal {
            $scanned[] = $remainder;

            return HandBackRefusal::RemainderHoldsCredential;
        });
        $checkout = self::createMock(BuildCheckout::class);
        $checkout->expects(self::never())->method('takeCheckedHead');
        $check = new HandBackCheck($checkout, $checks, new HandBackFile($checkout, new Filesystem(), $this->folder), new BuildChangeSize(new HardenedGit(), self::PRECHECK));

        $result = $check->check($this->request(), $this->built($this->remainder()));

        self::assertEquals(EndedStep::ofFailedChecks(BuildStep::HandBackCheck, 'the title or body of the remainder holds the value of a credential mounted into the build job'), $result);
        self::assertSame(["Add the export\n\nBuild it."], $scanned);
    }

    public function testARefusedPullRequestTextFailsTheChecksWithItsFixedReasonAndTheCloneNeverTakesTheHead(): void
    {
        $scanned = [];
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, str_repeat('a', 40), 0));
        $checks->method('refusalOfText')->willReturnCallback(static function (HandBack $handBack, string $text) use (&$scanned): HandBackRefusal {
            $scanned[] = $text;

            return HandBackRefusal::TextHoldsCredential;
        });
        $checkout = self::createMock(BuildCheckout::class);
        $checkout->expects(self::never())->method('takeCheckedHead');
        $check = new HandBackCheck($checkout, $checks, new HandBackFile($checkout, new Filesystem(), $this->folder), new BuildChangeSize(new HardenedGit(), self::PRECHECK));

        $result = $check->check($this->request(), $this->built());

        self::assertEquals(EndedStep::ofFailedChecks(BuildStep::HandBackCheck, 'the pull request text holds the value of a credential mounted into the build job'), $result);
        self::assertSame(["feat: x\n\nThe body."], $scanned);
    }

    public function testARemainderTheScanCannotReadIsTheFailureOfTheStep(): void
    {
        $failure = HandBackNotChecked::in('/mirror', 'the secret scan could not run');
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, str_repeat('a', 40), 0));
        $checks->method('refusalOfRemainder')->willThrowException($failure);

        self::assertSame($failure->getMessage(), $this->check($checks)->check($this->request(), $this->built($this->remainder())));
    }

    public function testAnAcceptedHeadOneCharacterAboveTheTargetFailsTheChecksAndTheCloneNeverTakesIt(): void
    {
        $head = $this->headInTheMirror(119882);
        $checkout = $this->mirrorCheckout();
        $checkout->expects(self::never())->method('takeCheckedHead');

        $result = $this->measuredCheck($checkout, $head)->check($this->request(), $this->built());

        self::assertEquals(EndedStep::ofFailedChecks(BuildStep::HandBackCheck, 'the change is 120001 characters of diff against main, above the build size target of 120000, so nothing is pushed'), $result);
        self::assertInstanceOf(EndedStep::class, $result);
        self::assertSame([BuildStepOutcome::Failed, OutcomeCause::FailedChecks], [$result->outcome, $result->cause]);
    }

    public function testAnAcceptedHeadOfExactlyTheTargetIsTakenIntoTheClone(): void
    {
        $head = $this->headInTheMirror(119881);
        $checkout = $this->mirrorCheckout();
        $checkout->expects(self::once())->method('takeCheckedHead')->with('acme', new BranchHead('task-7', $head), '/clone');

        $result = $this->measuredCheck($checkout, $head)->check($this->request(), $this->built());

        self::assertEquals(new AcceptedHandBack(null, $head, 0), $result);
    }

    public function testAnAcceptedHeadWhoseSizeCannotBeMeasuredStopsBeforeTheCloneTakesIt(): void
    {
        $this->headInTheMirror(10);
        $checkout = $this->mirrorCheckout();
        $checkout->expects(self::never())->method('takeCheckedHead');

        $result = $this->measuredCheck($checkout, str_repeat('0', 40))->check($this->request(), $this->built());

        self::assertSame('the size of the change could not be measured, so nothing is pushed', $result);
    }

    #[DataProvider('contradictoryMeasures')]
    public function testAMeasurementThatContradictsItsExitStatusOrTheTargetStopsBeforeTheCloneTakesIt(string $script): void
    {
        $head = $this->headInTheMirror(10);
        $checkout = $this->mirrorCheckout();
        $checkout->expects(self::never())->method('takeCheckedHead');
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, $head, 0));
        $handBack = new HandBackCheck($checkout, $checks, new HandBackFile($checkout, new Filesystem(), $this->folder), new BuildChangeSize(new HardenedGit(), __DIR__.'/../../Fixtures/'.$script));

        $result = $handBack->check($this->request(), $this->built());

        self::assertSame('the size of the change could not be measured, so nothing is pushed', $result);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function contradictoryMeasures(): iterable
    {
        yield 'within the target by exit status, above it by total' => ['size-within-but-above.sh'];
        yield 'above the target by exit status, within it by total' => ['size-above-but-within.sh'];
        yield 'another target than the build target' => ['size-other-target.sh'];
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-hand-back-check-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
        $this->history?->remove();
    }

    private function check(HandBackChecks $checks): HandBackCheck
    {
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('mirrorOf')->willReturn('/mirror');

        return new HandBackCheck($checkout, $checks, new HandBackFile($checkout, new Filesystem(), $this->folder), new BuildChangeSize(new HardenedGit(), self::PRECHECK));
    }

    private function built(?BuildRemainder $remainder = null): BuildJobOutcome
    {
        return new BuildJobOutcome(BuildVerdict::Built, 'BUNDLE', "feat: x\n\nThe body.", remainder: $remainder);
    }

    private function remainder(): BuildRemainder
    {
        return BuildRemainder::fromHandedBack('{"title":"Add the export","body":"Build it."}');
    }

    // Pushed to the mirror, because the hand-back leaves an accepted head there and the measure reads it from there.
    private function headInTheMirror(int $characters): string
    {
        $this->history = new BuildHistory();
        $head = $this->history->commitFile('src.php', str_repeat('a', $characters)."\n", 'feat: build the task');
        $this->history->push('task');

        return $head;
    }

    private function mirrorCheckout(): BuildCheckout&MockObject
    {
        $checkout = self::createMock(BuildCheckout::class);
        $checkout->method('mirrorOf')->willReturn((string) $this->history?->mirror);

        return $checkout;
    }

    private function measuredCheck(BuildCheckout $checkout, string $head): HandBackCheck
    {
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, $head, 0));

        return new HandBackCheck($checkout, $checks, new HandBackFile($checkout, new Filesystem(), $this->folder), new BuildChangeSize(new HardenedGit(), self::PRECHECK));
    }

    private function request(): BuildTaskRequest
    {
        return new BuildTaskRequest('acme', 7, 'remote', 'task-7', '/clone', 'image');
    }
}
