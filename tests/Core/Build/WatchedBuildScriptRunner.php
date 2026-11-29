<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use Intakt\Tests\Core\HandBack\BuildHistory;
use LogicException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Process\Process;

// Runs the real docker/job/build.sh on a scripted CLI and looks at its output as ContainerJobRunner does, with SIGUSR1 to the script for the engine's signal, because the build sandbox has no container engine.
// The first look waits until the script's report shows the CLI's commit, and each look moves the clock on by its seconds, so the looks' order and answers are forced and never left to timing.
final class WatchedBuildScriptRunner implements JobRunner
{
    private const string SCRIPT = __DIR__.'/../../../docker/job/build.sh';

    private const string COMMITTED = '/\A[0-9a-f]{40}\n/';

    /** @var list<bool> */
    public array $looks = [];

    private ?Process $script = null;

    public function __construct(
        private readonly BuildHistory $history,
        private readonly string $cli,
        private readonly MockClock $clock,
        private readonly int $secondsPerLook,
    ) {
    }

    public function run(JobSpec $spec, ?JobWatcher $watcher = null): JobResult
    {
        $watcher ?? throw new LogicException('The build job must be watched.');
        $output = $this->history->folder.'/output';
        $outputs = new JobOutputDirectories($this->history->folder);
        $script = $this->started($output);

        while ($script->isRunning() && !$this->lookedAt($watcher, $outputs, $output)) {
            usleep(100_000);
        }

        if (!$script->isRunning() && [] === $this->looks) {
            throw new LogicException('The build script ended before it was looked at: '.$script->getErrorOutput());
        }

        $script->wait();

        return new JobResult(new JobEnd(JobCause::Exited, (int) $script->getExitCode()), $outputs->read($output));
    }

    // True once the watcher asked to wind down, which the script was then signalled for.
    private function lookedAt(JobWatcher $watcher, JobOutputDirectories $outputs, string $output): bool
    {
        try {
            $soFar = $outputs->read($output);
        } catch (JobOutputRefused) {
            return false;
        }

        if (1 !== preg_match(self::COMMITTED, $soFar->contents('progress') ?? '')) {
            return false;
        }

        $this->clock->sleep($this->secondsPerLook);
        $this->looks[] = $windDown = $watcher->shouldWindDown($soFar);

        if ($windDown) {
            $this->script?->signal(SIGUSR1);
            $watcher->signalled();
        }

        return $windDown;
    }

    private function started(string $output): Process
    {
        $folder = $this->history->folder;
        foreach (['/job', '/bin', '/output'] as $made) {
            if (!is_dir($folder.$made)) {
                mkdir($folder.$made);
            }
        }
        file_put_contents($folder.'/prompt.md', "Build the task.\n");
        file_put_contents($folder.'/bin/claude', "#!/bin/sh\n".$this->cli."\n");
        chmod($folder.'/bin/claude', 0o755);
        // As the container sets them, and without the host's git variables, which would point git at another repository.
        $environment = ['HOME' => $folder.'/job', 'TMPDIR' => $folder.'/job', 'INTAKT_JOB_OUTPUT' => $output, 'PATH' => $folder.'/bin:'.getenv('PATH'), 'INTAKT_GATE_SLOTS' => false];
        foreach (array_keys([...getenv(), ...$_ENV]) as $name) {
            if (is_string($name) && str_starts_with($name, 'GIT_')) {
                $environment[$name] = false;
            }
        }

        $this->script = new Process(['/bin/sh', self::SCRIPT, $this->history->work, $folder.'/prompt.md', 'task', 'claude-sonnet-5-5', '7', '600', '', '1800'], null, $environment, timeout: 120);
        $this->script->start();

        return $this->script;
    }
}
