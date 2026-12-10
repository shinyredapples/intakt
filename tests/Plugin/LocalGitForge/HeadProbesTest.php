<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\Infrastructure\CommitSnapshots;
use Intakt\Plugin\LocalGitForge\Infrastructure\ProbeSandbox;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\HeadProbes;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ProbeAvailability;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewChangeInput;
use Intakt\Plugin\LocalGitForge\UseCase\RunProbe\ProbeRun;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(HeadProbes::class)]
#[CoversClass(ProbeAvailability::class)]
#[UsesClass(ContainerEngine::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ProbeBudget::class)]
#[UsesClass(ProbeCanary::class)]
#[UsesClass(ProbeRun::class)]
#[UsesClass(ProbeSandbox::class)]
#[UsesClass(CommitSnapshots::class)]
final class HeadProbesTest extends TestCase
{
    use SkipsWithoutProbeSandbox;

    // A stand-in for main's bin/probe that keeps its contract (output, then the exit code line) and answers as a working probe path would.
    private const string PASSING_HARNESS = <<<'PHP_WRAP'
    <?php
    echo "intakt probe canary: the instance answered\nexit code: 0\n";
    PHP_WRAP;

    private const string BROKEN_HARNESS = <<<'PHP_WRAP'
    <?php
    echo "unshare: unshare failed: Operation not permitted\nexit code: 1\n";
    exit(1);
    PHP_WRAP;

    private TemporaryRepository $repository;

    public function testAnInstallWithoutAContainerEngineRunsNoCanaryAndReportsProbesUnavailable(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $probes = new HeadProbes(new ContainerEngine(null), new ProbeRun(), $logger)->at($this->inputFor('main'), new CommitId(str_repeat('a', 40)));

        self::assertSame(ProbeAvailability::Unavailable, $probes);
    }

    public function testACanaryThatPassesAtTheHeadReportsProbesAvailable(): void
    {
        $head = $this->mainWithHarness(self::PASSING_HARNESS);

        self::assertSame(ProbeAvailability::Available, $this->probesOn('docker', $head));
    }

    public function testABrokenProbePathReportsTheCanaryFailedInsteadOfFindings(): void
    {
        $head = $this->mainWithHarness(self::BROKEN_HARNESS);

        self::assertSame(ProbeAvailability::CanaryFailed, $this->probesOn('docker', $head));
    }

    // The review already recorded its reviewers as failed for this value, so the canary still reports the path rather than ending the command.
    public function testARefusedEngineValueStillReportsTheCanary(): void
    {
        $head = $this->mainWithHarness(self::PASSING_HARNESS);

        self::assertSame(ProbeAvailability::Available, $this->probesOn('podman', $head));
    }

    public function testTheCanaryRunsAtTheHeadTheReviewReadEvenWhenTheBranchMovedOn(): void
    {
        $reviewed = $this->mainWithHarness(self::PASSING_HARNESS);
        $this->repository->commitFile('tests/Probe', 'a file where the probe folder belongs');

        self::assertSame(ProbeAvailability::Available, $this->probesOn('docker', $reviewed));
    }

    public function testABaseTheCanaryCannotReadReportsTheCanaryFailedWithAWarningInsteadOfThrowing(): void
    {
        $head = $this->mainWithHarness(self::PASSING_HARNESS);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('The canary probe could not run at the head, so probes are reported unavailable.');

        $probes = new HeadProbes(new ContainerEngine('docker'), new ProbeRun(), $logger)->at($this->inputFor('no-such-base'), $head);

        self::assertSame(ProbeAvailability::CanaryFailed, $probes);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('composer.json', '{"name": "intakt-test/probe"}');
        $this->repository->commitFile('bin/instance', "<?php\n");
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->repository->path.'-home');
        $this->repository->remove();
    }

    private function mainWithHarness(string $harness): CommitId
    {
        $this->repository->commitFile('bin/probe', $harness);
        $this->repository->checkoutNewBranch('feature');

        return new CommitId($this->repository->commitFile('src/Feature.php', "<?php\n"));
    }

    private function probesOn(string $engine, CommitId $head): ProbeAvailability
    {
        self::skipWithoutProbeSandbox();

        return new HeadProbes(new ContainerEngine($engine), new ProbeRun(), new NullLogger())->at($this->inputFor('main'), $head);
    }

    private function inputFor(string $base): ReviewChangeInput
    {
        $input = new ReviewChangeInput();
        $input->change = 'feature';
        $input->repository = $this->repository->path;
        $input->base = $base;

        return $input;
    }
}
