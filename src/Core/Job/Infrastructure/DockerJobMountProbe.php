<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobMountProbe;
use Intakt\Core\Job\Contract\JobMountProbeResult;
use Intakt\Core\Job\Contract\JobServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\ExceptionInterface;

// One short container per folder, each seeing only that folder at its own path, because a folder missing on the engine's host would otherwise only show when a job fails on it.
final readonly class DockerJobMountProbe implements JobMountProbe
{
    // The folders the user manual lists; JobMountSourcesTest keeps them in step with the classes that hand a job a folder (#4713).
    public const array FOLDERS = ['var/jobs', 'var/prompts', 'var/review-checkouts', 'var/boot-inputs', 'var/mirrors', 'var/hand-backs', 'var/dependency-snapshots', 'var/dependency-installs', 'var/gates-cache-runs', 'var/gates-caches'];
    public const string MARKER_NOT_FOUND = 'marker not found';
    // Shell builtins only, so it runs in any image with a POSIX shell; read needs the marker's newline to succeed.
    private const string CHECK = 'IFS= read -r seen < "$1" && [ "$seen" = "$2" ]';
    private const int SECONDS = 30;

    public function __construct(
        private DockerEngine $engine,
        private JobLocks $locks,
        private Filesystem $filesystem,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDirectory,
        // The proxy image, because every install with an engine needs it anyway and it has a POSIX shell.
        private EgressProxyImage $image,
    ) {
    }

    // The image is asked for once, because a build that fails would otherwise be tried again for every folder.
    public function probeEveryFolder(): array
    {
        try {
            $image = $this->image->ready();
        } catch (DockerEngineFailed|ExceptionInterface $failure) {
            return array_map(fn (string $folder): JobMountProbeResult => new JobMountProbeResult($this->projectDirectory.'/'.$folder, $failure->getMessage()), self::FOLDERS);
        }

        return array_map(fn (string $folder): JobMountProbeResult => $this->probe($folder, $image), self::FOLDERS);
    }

    private function probe(string $folder, string $image): JobMountProbeResult
    {
        $run = MountProbeRun::in($this->projectDirectory.'/'.$folder);

        // Not created here: the folder's owner creates it owner-only, and a probe must not leave it listable.
        if (!is_dir($run->folder)) {
            return new JobMountProbeResult($run->folder, 'the folder does not exist');
        }

        try {
            $this->filesystem->dumpFile($run->marker(), $run->token."\n");
            $failure = $this->failureSeenBy($run, $image);
        } catch (IOExceptionInterface|DockerEngineFailed|ExceptionInterface $caught) {
            $failure = $caught->getMessage();
        }

        return new JobMountProbeResult($run->folder, $this->removeMarker($run) ?? $failure);
    }

    // Under the run's job lock, as a job's container is, so the sweep before another job's run does not take the probe's container for an orphan.
    private function failureSeenBy(MountProbeRun $run, string $image): ?string
    {
        $lock = $this->locks->of($run->job());

        if (!$lock->acquire()) {
            return sprintf('the lock of %s is held by another process', $run->job()->value);
        }

        try {
            return $this->failureInContainerOf($run, $image);
        } finally {
            $lock->release();
        }
    }

    // A marker that cannot be removed must not hide this folder's result or the folders after it.
    private function removeMarker(MountProbeRun $run): ?string
    {
        try {
            $this->filesystem->remove($run->marker());
        } catch (IOExceptionInterface $failure) {
            return $failure->getMessage();
        }

        return null;
    }

    private function failureInContainerOf(MountProbeRun $run, string $image): ?string
    {
        $container = $this->engine->create($run->containerName(), $this->definitionOf($run, $image));

        try {
            return $this->failureOf($container);
        } finally {
            $this->engine->remove($container);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function definitionOf(MountProbeRun $run, string $image): array
    {
        return [
            'Image' => $image,
            'Entrypoint' => ['/bin/sh', '-c', self::CHECK, MountProbeRun::NAME, $run->marker(), $run->token],
            'Cmd' => [],
            // The ids jobs run as, so the probe reads the folder as a job would.
            'User' => sprintf('%d:%d', posix_getuid(), posix_getgid()),
            'Labels' => [JobServices::JOB_LABEL => $run->job()->value],
            'NetworkDisabled' => true,
            'HostConfig' => [
                'ReadonlyRootfs' => true,
                'Mounts' => [['Type' => 'bind', 'Source' => $run->folder, 'Target' => $run->folder, 'ReadOnly' => true]],
                'NetworkMode' => 'none',
                'CapDrop' => ['ALL'],
                'SecurityOpt' => ['no-new-privileges'],
            ],
        ];
    }

    private function failureOf(string $container): ?string
    {
        $this->engine->start($container);
        $this->engine->waitForExit($container, self::SECONDS);
        $state = $this->engine->state($container);

        if ($state->running) {
            return sprintf('the probe container did not finish within %d seconds', self::SECONDS);
        }

        return 0 === $state->exitCode ? null : self::MARKER_NOT_FOUND;
    }
}
