<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeRan;
use Intakt\Core\Review\Contract\ProbeTarget;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Core\Review\Contract\UntrustedSource;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Intakt\Plugin\Forge\Contract\CommitId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

#[CoversClass(ReviewProbes::class)]
#[CoversClass(JobProbes::class)]
#[CoversClass(ProbeRan::class)]
#[CoversClass(ProbeTarget::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(Evidence::class)]
#[UsesClass(Fence::class)]
#[UsesClass(FencedText::class)]
#[UsesClass(ProbeBudget::class)]
#[UsesClass(ProbeCanary::class)]
#[UsesClass(ProbeFile::class)]
#[UsesClass(ProbeOutcome::class)]
#[UsesClass(RunProbe::class)]
final class ReviewProbesTest extends TestCase
{
    private const string HEAD = '0123456789abcdef0123456789abcdef01234567';

    private const string MAIN = '89abcdef0123456789abcdef0123456789abcdef';

    /** @var list<RunProbe> */
    private array $dispatched = [];

    /** @var list<ProbeOutcome> */
    private array $outcomes = [];

    public function testAProbeRunsAtThePinnedHeadWithTheHarnessCommitAndItsOutputComesBackFenced(): void
    {
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran(1, "total: 3\n", 2.0);

        $answer = $this->probes()->answer($probes = $this->review(), $this->probe(), 900);

        self::assertSame([ProbeCanary::NAME, 'CartProbe.php'], array_map(static fn (RunProbe $run): string => $run->probe->name, $this->dispatched));
        self::assertSame([self::HEAD, self::MAIN], [$this->dispatched[1]->at->commit->hash, $this->dispatched[1]->harness->hash]);
        self::assertStringContainsString('The probe CartProbe.php ran and exited with 1.', $answer);
        self::assertStringContainsString(new Fence()->wrap(UntrustedSource::ToolResult, "total: 3\n")->rendered(), $answer);
        self::assertEquals(new Evidence($this->probe()->content, "total: 3\n"), $probes->shownBy('CartProbe.php')?->asEvidence());
    }

    public function testEachRunIsChargedToTheOneBudgetOfTheReviewAndTheCanaryRunsOnce(): void
    {
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran(0, 'one', 2.5);
        $this->outcomes[] = ProbeOutcome::ran(0, 'two', 1.0);
        $probes = $this->review();

        (void) $this->probes()->answer($probes, $this->probe(), 900);
        (void) $this->probes()->answer($probes, $this->probe(), 900);

        self::assertCount(3, $this->dispatched);
        self::assertEquals(new ProbeBudget(8, 296), $probes->budget());
        self::assertSame('two', $probes->shownBy('CartProbe.php')?->outcome->output);
    }

    public function testASpentBudgetIsRefusedWithoutRunningAnything(): void
    {
        $probes = $this->review();
        for ($run = 0; $run < 10; ++$run) {
            $probes->keepRun(new ProbeRan($this->probe(), ProbeOutcome::ran(0, '', 0.1)));
        }

        $answer = $this->probes()->answer($probes, $this->probe(), 900);

        self::assertSame([], $this->dispatched);
        self::assertSame('The review\'s probe budget is spent (0 runs and 290 seconds left). No probe ran, and there is no output.', $answer);
    }

    public function testAFailedCanaryRefusesTheProbeWithoutRunningItOrChargingTheBudget(): void
    {
        $this->outcomes[] = ProbeOutcome::pathBroken('no container engine');
        $probes = $this->review();

        $answer = $this->probes()->answer($probes, $this->probe(), 900);
        $again = $this->probes()->answer($probes, $this->probe(), 900);

        self::assertSame([ProbeCanary::NAME], array_map(static fn (RunProbe $run): string => $run->probe->name, $this->dispatched));
        self::assertSame('Probes are unavailable in this review: Intakt\'s canary probe failed at this head, so the probe path is broken. No probe ran, and there is no output.', $answer);
        self::assertSame($answer, $again);
        self::assertEquals(ProbeBudget::forOneReview(), $probes->budget());
    }

    public function testARoundWithoutARecordedRepositoryRefusesEveryProbeAsUnavailable(): void
    {
        $answer = $this->probes()->answer(new JobProbes(), $this->probe(), 900);

        self::assertSame([], $this->dispatched);
        self::assertSame('Probes are unavailable in this review: Intakt recorded no repository for this round to run them in. No probe ran, and there is no output.', $answer);
    }

    public function testAJobWithoutTimeLeftRefusesTheProbe(): void
    {
        $answer = $this->probes()->answer($this->review(), $this->probe(), 0);

        self::assertSame([], $this->dispatched);
        self::assertSame('The review job has no time left for a probe. No probe ran, and there is no output.', $answer);
    }

    public function testAProbeGetsNoMoreSecondsThanTheJobHasLeft(): void
    {
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran(0, '', 1.0);

        (void) $this->probes()->answer($this->review(), $this->probe(), 42);

        self::assertEquals(new ProbeBudget(10, 42), $this->dispatched[1]->budget);
    }

    public function testAProbeQueryThatThrowsIsABrokenPathThatShowsNothingAboutTheHead(): void
    {
        $this->givenTheCanaryPasses();
        $probes = $this->review();

        $answer = $this->probes()->answer($probes, $this->probe(), 900);

        self::assertStringContainsString('The probe CartProbe.php did not run, so there is no output of it', $answer);
        self::assertNull($probes->shownBy('CartProbe.php'));
        self::assertSame(9, $probes->budget()->runs);
    }

    public function testATimedOutProbeIsChargedAndMayBeCited(): void
    {
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::timedOut('the probe ran past its 42 seconds.', 42.0);
        $probes = $this->review();

        $answer = $this->probes()->answer($probes, $this->probe(), 900);

        self::assertStringStartsWith('The probe CartProbe.php was stopped: the probe ran past its 42 seconds.', $answer);
        self::assertNotNull($probes->shownBy('CartProbe.php'));
    }

    private function givenTheCanaryPasses(): void
    {
        $this->outcomes[] = ProbeOutcome::ran(0, ProbeCanary::KNOWN_LINE."\n", 1.0);
    }

    private function probes(): ReviewProbes
    {
        return new ReviewProbes(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([RunProbe::class => [$this->answered(...)]]))]));
    }

    private function answered(RunProbe $run): ProbeOutcome
    {
        $this->dispatched[] = $run;

        return array_shift($this->outcomes) ?? throw new RuntimeException('the sandbox is gone');
    }

    private function review(): JobProbes
    {
        return new JobProbes(new ProbeTarget(new BootAt('demo', new ChangeSource('/repositories/demo', 'main'), new CommitId(self::HEAD), ''), new CommitId(self::MAIN)));
    }

    private function probe(): ProbeFile
    {
        return new ProbeFile('CartProbe.php', "<?php\necho 'total: ', 1 + 2, \"\\n\";\n");
    }
}
