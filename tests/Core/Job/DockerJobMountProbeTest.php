<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobMountProbeResult;
use Intakt\Core\Job\Infrastructure\ContainerState;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\DockerJobMountProbe;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Intakt\Core\Job\Infrastructure\EgressProxySources;
use Intakt\Core\Job\Infrastructure\EngineAnswer;
use Intakt\Core\Job\Infrastructure\InstallLabels;
use Intakt\Core\Job\Infrastructure\JobInstall;
use Intakt\Core\Job\Infrastructure\JobLocks;
use Intakt\Core\Job\Infrastructure\MountProbeRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\Process;

#[CoversClass(DockerJobMountProbe::class)]
#[CoversClass(MountProbeRun::class)]
#[CoversClass(JobMountProbeResult::class)]
#[UsesClass(DockerEngine::class)]
#[UsesClass(EgressProxyImage::class)]
#[UsesClass(EgressProxySources::class)]
#[UsesClass(EngineAnswer::class)]
#[UsesClass(ContainerState::class)]
#[UsesClass(InstallLabels::class)]
#[UsesClass(JobInstall::class)]
#[UsesClass(DockerEngineFailed::class)]
#[UsesClass(JobLocks::class)]
#[UsesClass(JobId::class)]
final class DockerJobMountProbeTest extends TestCase
{
    private FakeDockerEngine $fake;
    private LockFactory $locks;
    private string $project;

    public function testEveryFolderAContainerSeesIsReportedWithoutFailure(): void
    {
        $results = $this->probe();

        self::assertSame(array_map($this->folder(...), DockerJobMountProbe::FOLDERS), array_map(static fn (JobMountProbeResult $result): string => $result->folder, $results));
        self::assertSame(array_fill(0, count(DockerJobMountProbe::FOLDERS), null), array_map(static fn (JobMountProbeResult $result): ?string => $result->failure, $results));
    }

    public function testAFolderTheEngineRefusesIsReportedByNameWithTheEngineError(): void
    {
        $this->fake->mountProbes->refuse($this->folder('var/mirrors'));

        $failures = $this->failuresByFolder();

        self::assertSame('The Docker Engine refused containers/create with status 400: invalid mount config for type "bind": bind source path does not exist: '.$this->folder('var/mirrors'), $failures[$this->folder('var/mirrors')]);
        self::assertSame([], array_filter($failures, fn (?string $failure, string $folder): bool => null !== $failure && $folder !== $this->folder('var/mirrors'), ARRAY_FILTER_USE_BOTH));
    }

    public function testAFolderWhoseMarkerTheContainerCannotSeeIsReportedAsMarkerNotFound(): void
    {
        $this->fake->mountProbes->hide($this->folder('var/jobs'));

        $failures = $this->failuresByFolder();

        self::assertSame(DockerJobMountProbe::MARKER_NOT_FOUND, $failures[$this->folder('var/jobs')]);
        self::assertNull($failures[$this->folder('var/prompts')]);
    }

    public function testEachProbeMountsOnlyItsFolderReadOnlyAtTheSamePath(): void
    {
        $this->probe();

        $mounts = array_map(static fn (array $definition): mixed => $definition['HostConfig']['Mounts'] ?? null, $this->fake->mountProbeDefinitions());

        self::assertSame(array_map(fn (string $folder): array => [['Type' => 'bind', 'Source' => $this->folder($folder), 'Target' => $this->folder($folder), 'ReadOnly' => true]], DockerJobMountProbe::FOLDERS), $mounts);
    }

    public function testEachProbeRunsWithTheHardeningOfAJob(): void
    {
        $this->probe();

        foreach ($this->fake->mountProbeDefinitions() as $definition) {
            self::assertSame(sprintf('%d:%d', posix_getuid(), posix_getgid()), $definition['User']);
            self::assertTrue($definition['NetworkDisabled']);
            self::assertSame(['ReadonlyRootfs' => true, 'NetworkMode' => 'none', 'CapDrop' => ['ALL'], 'SecurityOpt' => ['no-new-privileges']], array_diff_key($definition['HostConfig'], ['Mounts' => true]));
        }
    }

    public function testEveryProbeRunsInTheProxyImageOfTheReleaseAlsoAfterAnUpdate(): void
    {
        $this->fake->images->holdOnly('intakt-egress-proxy');

        $this->probe();

        $asked = $this->fake->images->asked();
        self::assertCount(1, $asked);
        self::assertStringStartsWith('intakt-egress-proxy:', $asked[0]);
        self::assertSame(array_fill(0, count(DockerJobMountProbe::FOLDERS), $asked[0]), array_column($this->fake->mountProbeDefinitions(), 'Image'));
    }

    public function testEveryFolderReportsAProxyImageThatCannotBeBuiltAfterOneTry(): void
    {
        $this->fake->images->holdOnly('intakt-egress-proxy');
        $this->fake->images->failBuildsWith('no route to host');

        $failures = $this->failuresByFolder();

        self::assertCount(count(DockerJobMountProbe::FOLDERS), array_filter($failures, static fn (?string $failure): bool => str_contains((string) $failure, 'no route to host')));
        self::assertCount(1, $this->fake->images->asked());
        self::assertSame([], $this->fake->mountProbeDefinitions());
    }

    public function testTheProbeLeavesNoContainerAndNoMarkerBehindAlsoAfterAFailure(): void
    {
        $this->fake->mountProbes->hide($this->folder('var/jobs'));
        $this->fake->mountProbes->refuse($this->folder('var/prompts'));

        $this->probe();

        self::assertSame([], $this->fake->containerIds());
        self::assertSame([], array_merge(...array_map(fn (string $folder): array => array_values(array_diff((array) scandir($this->folder($folder)), ['.', '..'])), DockerJobMountProbe::FOLDERS)));
    }

    public function testAProbeThatDoesNotFinishInTimeIsReportedAndRemoved(): void
    {
        $this->fake->mountProbes->hang();

        $failures = $this->failuresByFolder();

        self::assertSame('the probe container did not finish within 30 seconds', $failures[$this->folder('var/jobs')]);
        self::assertSame([], $this->fake->containerIds());
    }

    public function testAFolderIntaktCannotWriteItsMarkerIntoIsReportedWithoutAContainer(): void
    {
        new Filesystem()->remove($this->folder('var/hand-backs'));
        new Filesystem()->dumpFile($this->folder('var/hand-backs'), 'a file where the folder belongs');

        $failures = $this->failuresByFolder();

        self::assertSame('the folder does not exist', $failures[$this->folder('var/hand-backs')]);
        self::assertCount(count(DockerJobMountProbe::FOLDERS) - 1, $this->fake->mountProbeDefinitions());
    }

    public function testAFolderThatDoesNotExistIsReportedAndNotCreated(): void
    {
        new Filesystem()->remove($this->folder('var/mirrors'));

        $failures = $this->failuresByFolder();

        self::assertSame('the folder does not exist', $failures[$this->folder('var/mirrors')]);
        self::assertDirectoryDoesNotExist($this->folder('var/mirrors'));
        self::assertNull($failures[$this->folder('var/hand-backs')]);
    }

    public function testAMarkerThatCannotBeRemovedIsReportedAndTheNextFoldersAreStillProbed(): void
    {
        $filesystem = self::createStub(Filesystem::class);
        $filesystem->method('remove')->willThrowException(new IOException('cannot remove the marker'));

        $results = $this->probe($filesystem);

        self::assertCount(count(DockerJobMountProbe::FOLDERS), $results);
        self::assertSame(array_fill(0, count($results), 'cannot remove the marker'), array_map(static fn (JobMountProbeResult $result): ?string => $result->failure, $results));
    }

    public function testALockBackendFailureIsReportedPerFolderAndTheNextFoldersAreStillProbed(): void
    {
        $store = self::createStub(PersistingStoreInterface::class);
        $store->method('exists')->willReturn(false);
        $store->method('save')->willThrowException(new LockAcquiringException('the lock store is down'));
        $this->locks = new LockFactory($store);

        $results = $this->probe();

        self::assertCount(count(DockerJobMountProbe::FOLDERS), $results);
        self::assertCount(count($results), array_filter($results, static fn (JobMountProbeResult $result): bool => str_starts_with((string) $result->failure, 'Failed to acquire the')));
    }

    public function testEveryFolderReportsTheEngineErrorWhenTheEngineIsDown(): void
    {
        $this->fake->goDown();

        $failures = $this->failuresByFolder();

        self::assertCount(count(DockerJobMountProbe::FOLDERS), array_filter($failures, static fn (?string $failure): bool => str_starts_with((string) $failure, 'The Docker Engine is not reachable')));
    }

    public function testEachProbeUsesNewNamesSoTwoProbesNeverMeet(): void
    {
        $this->probe();
        $this->probe();

        $markers = array_map(static fn (array $definition): string => $definition['Entrypoint'][4], $this->fake->mountProbeDefinitions());

        self::assertCount(2 * count(DockerJobMountProbe::FOLDERS), array_unique($markers));
    }

    public function testTheProbeHoldsItsJobLockWhileItsContainerRunsSoASweepLeavesItAlone(): void
    {
        $held = [];
        $this->fake->mountProbes->whenStarted(function (string $job) use (&$held): void {
            $held[] = !$this->locks->createLock('intakt-job-'.$job)->acquire();
        });

        $this->probe();

        self::assertSame(array_fill(0, count(DockerJobMountProbe::FOLDERS), true), $held);
        self::assertTrue($this->locks->createLock('intakt-job-'.$this->fake->mountProbeDefinitions()[0]['Labels']['intakt.job'])->acquire());
    }

    public function testTheCheckPassesOnlyForTheMarkerItWasGiven(): void
    {
        $this->probe();
        $entrypoint = $this->fake->mountProbeDefinitions()[0]['Entrypoint'];
        $marker = $this->folder('var/jobs').'/marker';
        new Filesystem()->dumpFile($marker, "right\n");

        self::assertSame([true, false, false], [$this->check($entrypoint, $marker, 'right'), $this->check($entrypoint, $marker, 'wrong'), $this->check($entrypoint, $marker.'-missing', 'right')]);
    }

    protected function setUp(): void
    {
        $this->fake = new FakeDockerEngine();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->project = sys_get_temp_dir().'/intakt-mount-probe-'.bin2hex(random_bytes(6));

        foreach (DockerJobMountProbe::FOLDERS as $folder) {
            new Filesystem()->mkdir($this->folder($folder));
        }
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->project);
    }

    /**
     * @return list<JobMountProbeResult>
     */
    private function probe(?Filesystem $filesystem = null): array
    {
        $engine = new DockerEngine($this->fake->client(), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));

        return new DockerJobMountProbe($engine, new JobLocks($this->locks), $filesystem ?? new Filesystem(), $this->project, ShippedEgressProxyImage::on($engine))->probeEveryFolder();
    }

    private function folder(string $folder): string
    {
        return $this->project.'/'.$folder;
    }

    /**
     * @return array<string, ?string>
     */
    private function failuresByFolder(): array
    {
        $results = $this->probe();

        return array_combine(array_map(static fn (JobMountProbeResult $result): string => $result->folder, $results), array_map(static fn (JobMountProbeResult $result): ?string => $result->failure, $results));
    }

    /**
     * @param list<string> $entrypoint
     */
    // Run here with the host's /bin/sh, because the build sandbox has no engine to run the probe image in.
    private function check(array $entrypoint, string $marker, string $token): bool
    {
        $process = new Process([...array_slice($entrypoint, 0, 4), $marker, $token]);
        $process->run();

        return $process->isSuccessful();
    }
}
