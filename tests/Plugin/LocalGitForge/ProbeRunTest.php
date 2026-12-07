<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeState;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FileContent;
use Intakt\Plugin\Forge\Contract\FileNotFoundAtHead;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\CommitSnapshots;
use Intakt\Plugin\LocalGitForge\Infrastructure\ComposerInstall;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\UseCase\RunProbe\ProbeRun;
use Intakt\Plugin\LocalGitForge\UseCase\RunProbe\RunProbeHandler;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ProbeRun::class)]
#[CoversClass(RunProbeHandler::class)]
#[CoversClass(CommitSnapshots::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ComposerInstall::class)]
#[UsesClass(FileContent::class)]
#[UsesClass(FileNotFoundAtHead::class)]
#[UsesClass(ForgeReadFailed::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(LocalGitForge::class)]
#[UsesClass(LocalRepository::class)]
#[UsesClass(NameStatusParser::class)]
#[UsesClass(ProbeBudget::class)]
#[UsesClass(ProbeFile::class)]
#[UsesClass(ProbeOutcome::class)]
#[UsesClass(RunProbe::class)]
final class ProbeRunTest extends TestCase
{
    // A stand-in that keeps the contract of bin/probe (output, then the exit code line), so a test needs no namespaces and can tell main's bin/probe from the head's.
    private const string PROBE_HARNESS = <<<'PHP_WRAP'
    <?php
    passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg($argv[1]), $code);
    echo "exit code: {$code}\n";
    exit($code);
    PHP_WRAP;

    private TemporaryRepository $repository;
    private CommitId $main;

    public function testAProbeRunsThroughBinProbeAndAnswersItsOutputAndExitCode(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\necho \"the cart keeps its discount\\n\";\nexit(3);\n");

        self::assertSame(ProbeState::Ran, $outcome->state);
        self::assertSame(3, $outcome->exitCode);
        self::assertSame("the cart keeps its discount\nexit code: 3\n", $outcome->output);
    }

    public function testTheProbeRunsWithMainsBinProbeRatherThanTheHeadsOwn(): void
    {
        $head = $this->repository->commitFile('bin/probe', "<?php\necho \"the head's own probe path\\n\";\n");

        $outcome = $this->probeAt($head, "<?php\necho \"probed\\n\";\n");

        self::assertSame("probed\nexit code: 0\n", $outcome->output);
    }

    public function testNothingAProbeWritesReachesTheBranchOrTheRepository(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $this->probeAt($head, "<?php\nfile_put_contents('written-by-probe', 'x');\nfile_put_contents(__DIR__.'/Another.php', 'x');\n");

        self::assertSame($head, trim($this->repository->log('-1', '--format=%H')));
        self::assertFileDoesNotExist($this->repository->path.'/written-by-probe');
        self::assertFileDoesNotExist($this->repository->path.'/tests/Probe/Another.php');
        self::assertCount(1, $this->repository->worktrees());
    }

    public function testAFailedInstallWithMainsLockFileIsTheInstallsFault(): void
    {
        $head = $this->repository->commitFile('composer.json', '{"name": ');

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::MainLockFailed, $outcome->state);
        self::assertStringStartsWith('composer install failed: ', $outcome->output);
    }

    public function testAFailedInstallWithTheHeadsOwnLockFileIsToldApart(): void
    {
        $this->repository->commitFile('composer.lock', '{"packages": []}');
        $head = $this->repository->commitFile('composer.json', '{"name": ');

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::HeadLockFailed, $outcome->state);
    }

    public function testAMainWithoutBinProbeIsABrokenProbePathRatherThanAnException(): void
    {
        $this->repository->checkout('main');
        $main = new CommitId($this->repository->removeFile('bin/probe'));

        $outcome = new ProbeRun()->of(new RunProbe($this->at($main->hash), $main, new ProbeFile('Canary.php', "<?php\n"), ProbeBudget::forOneReview()));

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertNull($outcome->exitCode);
    }

    public function testAHeadWhoseProbeFolderIsAFileIsABrokenProbePath(): void
    {
        $head = $this->repository->commitFile('tests/Probe', 'not a folder');

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertSame('The commit has a tests/Probe that is not a plain folder, so the probe cannot be placed in it.', $outcome->output);
    }

    public function testAProbeThatHangsPastItsOwnLimitEndsAsTimedOut(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = new ProbeRun(probeSeconds: 1)->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Hangs.php', "<?php\nsleep(30);\n"), ProbeBudget::forOneReview()));

        self::assertSame(ProbeState::TimedOut, $outcome->state);
        self::assertSame('bin/probe passed its time limit of 1 seconds.', $outcome->output);
    }

    public function testAProbeGetsOnlyTheSecondsItsReviewHasLeft(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Hangs.php', "<?php\nsleep(30);\n"), new ProbeBudget(5, 1)));

        self::assertSame(ProbeState::TimedOut, $outcome->state);
        self::assertSame('bin/probe passed its time limit of 1 seconds.', $outcome->output);
        self::assertGreaterThanOrEqual(1.0, $outcome->seconds);
        self::assertLessThan(30.0, $outcome->seconds);
    }

    public function testAProbeThatRanIsChargedItsOwnRunTime(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\nusleep(300000);\n");

        self::assertSame(ProbeState::Ran, $outcome->state);
        self::assertGreaterThanOrEqual(0.3, $outcome->seconds);
    }

    #[TestWith([0, 300])]
    #[TestWith([10, 0])]
    public function testAReviewWithoutBudgetLeftRunsNoProbeAndTakesNoSnapshot(int $runs, int $seconds): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Probe.php', "<?php\nfile_put_contents('/dev/stderr', 'ran');\n"), new ProbeBudget($runs, $seconds)));

        self::assertSame(ProbeState::OutOfBudget, $outcome->state);
        self::assertSame(sprintf('The review\'s probe budget is spent (%d runs and %d seconds left).', $runs, $seconds), $outcome->output);
        self::assertSame(0.0, $outcome->seconds);
        self::assertDirectoryDoesNotExist($this->repository->path.'-home');
    }

    public function testOnlyTheTailOfALongOutputIsKept(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\necho str_repeat('a', 20000), \"the end\\n\";\n");

        self::assertStringStartsWith('...', $outcome->output);
        self::assertStringEndsWith("the end\nexit code: 0\n", $outcome->output);
        self::assertSame(8192 + 3, strlen($outcome->output));
    }

    public function testTheQueryHandlerRunsTheProbe(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = new RunProbeHandler(new ProbeRun())(new RunProbe($this->at($head), $this->main, new ProbeFile('Canary.php', "<?php\necho 'ok';\n"), ProbeBudget::forOneReview()));

        self::assertSame("okexit code: 0\n", $outcome->output);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('composer.json', '{"name": "intakt-test/probe"}');
        $this->repository->commitFile('bin/instance', "<?php\n");
        $this->main = new CommitId($this->repository->commitFile('bin/probe', self::PROBE_HARNESS));
        $this->repository->checkoutNewBranch('feature');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->repository->path.'-home');
        $this->repository->remove();
    }

    private function probeAt(string $head, string $probe): ProbeOutcome
    {
        return new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Probe.php', $probe), ProbeBudget::forOneReview()));
    }

    private function at(string $commit): BootAt
    {
        return new BootAt(new ChangeSource($this->repository->path, 'main'), new CommitId($commit));
    }
}
