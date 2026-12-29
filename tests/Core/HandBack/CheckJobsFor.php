<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack;

use Doctrine\DBAL\DriverManager;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\HandBack\Infrastructure\DependencySnapshotLinks;
use Intakt\Core\HandBack\Infrastructure\DependencySnapshotPins;
use Intakt\Core\HandBack\Infrastructure\DependencySnapshots;
use Intakt\Core\HandBack\Infrastructure\DependencySnapshotUses;
use Intakt\Core\HandBack\Infrastructure\GatesCaches;
use Intakt\Core\HandBack\Infrastructure\StoredCheckResults;
use Intakt\Core\HandBack\UseCase\CheckHandBack\BundleFile;
use Intakt\Core\HandBack\UseCase\CheckHandBack\BundleSecretScan;
use Intakt\Core\HandBack\UseCase\CheckHandBack\CheckHandBack;
use Intakt\Core\HandBack\UseCase\CheckHandBack\IncomingObjects;
use Intakt\Core\HandBack\UseCase\CheckHandBack\RepositoryGit;
use Intakt\Core\HandBack\UseCase\CheckHandBack\StrippedCommits;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckDependencies;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckedLockFiles;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckGatesCache;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckHeadInJob;
use Intakt\Core\HandBack\UseCase\RunCheckJob\DependencyJobs;
use Intakt\Core\HandBack\UseCase\RunCheckJob\LostContentCheck;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Plugin\Gate\Contract\Gate;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

// Shared by every test that runs a check, because a check needs a snapshot store, an install folder and locks, kept in one scratch folder so a test removes them with it.
final readonly class CheckJobsFor
{
    public const string CHECK_SCRIPT = __DIR__.'/../../../docker/job/check.sh';

    public const string INSTALL_SCRIPT = __DIR__.'/../../../docker/job/install.sh';

    public function __construct(private string $folder, private ?StoredCheckResults $results = null, private LoggerInterface $logger = new NullLogger(), private ?LockFactory $gatesCacheRunLocks = null)
    {
    }

    public function runCheckJob(JobRunner $runner, ?Gate $gate = null, ?ClockInterface $clock = null): RunCheckJob
    {
        $git = new RepositoryGit(new HardenedGit());

        return new RunCheckJob(
            new CheckHandBack($git, new BundleFile(), new StrippedCommits(), new IncomingObjects(), new BundleSecretScan('gitleaks')),
            new LostContentCheck($git),
            $this->headInJob($runner, $gate, $clock),
        );
    }

    public function headInJob(JobRunner $runner, ?Gate $gate = null, ?ClockInterface $clock = null): CheckHeadInJob
    {
        $gate ??= new PhpGate();

        return new CheckHeadInJob(
            $this->dependencies($runner, $gate),
            $this->gatesCache($runner, $gate),
            $runner,
            $gate,
            new Filesystem(),
            $clock ?? new MockClock('2026-11-20 10:00:00 UTC'),
            $this->results ?? $this->unkeptResults(),
            self::CHECK_SCRIPT,
        );
    }

    // An empty database without the table, because a test that reads no result back needs none, and the store only logs a record it cannot write.
    public function unkeptResults(): StoredCheckResults
    {
        return new StoredCheckResults(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), new NullLogger());
    }

    public function dependencies(JobRunner $runner, Gate $gate): CheckDependencies
    {
        return new CheckDependencies($gate, new CheckedLockFiles(new RepositoryGit(new HardenedGit())), $this->dependencyJobs($runner, $gate), $this->snapshots());
    }

    public function gatesCache(JobRunner $runner, Gate $gate): CheckGatesCache
    {
        return new CheckGatesCache(
            $gate,
            new RepositoryGit(new HardenedGit()),
            $this->dependencyJobs($runner, $gate),
            $this->gatesCaches('2026-11-20 10:00:00 UTC'),
            new Filesystem(),
            $this->gatesCacheRunLocks ?? $this->locks(),
            $this->logger,
            $this->folder.'/gates-cache-runs',
        );
    }

    public function gatesCaches(string $now): GatesCaches
    {
        return new GatesCaches($this->folder.'/gates-caches', $this->locks(), new Filesystem(), new DependencySnapshotLinks(new Filesystem()), new DependencySnapshotPins(new Filesystem()), new MockClock($now));
    }

    public function snapshots(): DependencySnapshots
    {
        return new DependencySnapshots(
            $this->folder.'/dependency-snapshots',
            10,
            $this->locks(),
            new Filesystem(),
            new DependencySnapshotUses(new Filesystem()),
            new DependencySnapshotLinks(new Filesystem()),
            new DependencySnapshotPins(new Filesystem()),
        );
    }

    // A new factory on the same folder each time, because two orchestrator processes share one lock folder and not one factory.
    public function locks(): LockFactory
    {
        return new LockFactory(new FlockStore($this->folder.'/locks'));
    }

    public function snapshotsFolder(): string
    {
        return $this->folder.'/dependency-snapshots';
    }

    private function dependencyJobs(JobRunner $runner, Gate $gate): DependencyJobs
    {
        return new DependencyJobs($runner, $gate, $this->snapshots(), new Filesystem(), $this->locks(), self::INSTALL_SCRIPT, $this->folder.'/dependency-installs');
    }
}
