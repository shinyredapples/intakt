<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Closure;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobOutput;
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

// Runs the real build.sh and looks at its output as ContainerJobRunner does, because the sandbox has no container engine; the first look waits for a report of the CLI's commit with no command running, because a report taken while git commit still exits shows it running until the next report, and each moves the clock on, so the looks are forced, never timed.
final class WatchedBuildScriptRunner implements JobRunner
{
    private const string SCRIPT = __DIR__.'/../../../docker/job/build.sh';

    private const string COMMITTED = '/\A[0-9a-f]{40}\nidle\n(?:(?:call|result|error) [0-9a-f]{40}\n)*\z/';

    /** @var list<bool> */
    public array $looks = [];

    public int $refusedLooks = 0;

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
        $read = fn (): JobOutput => new JobOutputDirectories($this->history->folder)->read($output, $spec->optionalOutput);
        $script = $this->started($output);

        while ($script->isRunning() && !$this->lookedAt($watcher, $read, $output)) {
            usleep(100_000);
        }

        if (!$script->isRunning() && [] === $this->looks) {
            throw new LogicException('The build script ended before it was looked at: '.$script->getErrorOutput());
        }

        $script->wait();

        return new JobResult(new JobEnd(JobCause::Exited, (int) $script->getExitCode()), $read());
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

        $this->script = new Process(['/bin/sh', '-c', $this->scriptReportingEverySecond(), 'intakt-build', $this->history->work, $folder.'/prompt.md', 'task', 'claude-sonnet-5-5', '7', '600', '', '1800'], null, $environment, timeout: 120);
        $this->script->start();

        return $this->script;
    }

    // Every ten seconds in the job, but here each test would spend that wait once per database engine, and the engine jobs have a time limit.
    private function scriptReportingEverySecond(): string
    {
        $script = (string) file_get_contents(self::SCRIPT);
        $pause = "\n            sleep 10\n        done\n";

        return 1 === substr_count($script, $pause)
            ? str_replace($pause, "\n            sleep 1\n        done\n", $script)
            : throw new LogicException('The build script no longer pauses its progress reporter in the form this runner replaces.');
    }

    // True once the watcher asked to wind down, because the script was then signalled and only its end is left to wait for; a refused output is still a look, as the runner takes it.
    /**
     * @param Closure(): JobOutput $read
     */
    private function lookedAt(JobWatcher $watcher, Closure $read, string $output): bool
    {
        try {
            $soFar = $read();
        } catch (JobOutputRefused) {
            $soFar = null;
        }

        if (1 !== preg_match(self::COMMITTED, $this->reportIn($soFar, $output))) {
            return false;
        }

        $this->clock->sleep($this->secondsPerLook);
        $this->looks[] = $windDown = $this->asks($watcher, $soFar);

        if ($windDown) {
            $this->script?->signal(SIGUSR1);
            $watcher->signalled();
        }

        return $windDown;
    }

    // A refused output's report is read past the runner's bounds, because its look must still come after the commit as a readable one does; the watcher never sees it.
    private function reportIn(?JobOutput $soFar, string $output): string
    {
        if ($soFar instanceof JobOutput) {
            return $soFar->contents('progress') ?? '';
        }

        $report = is_file($output.'/progress') ? file_get_contents($output.'/progress') : false;

        return false === $report ? '' : $report;
    }

    private function asks(JobWatcher $watcher, ?JobOutput $soFar): bool
    {
        if ($soFar instanceof JobOutput) {
            return $watcher->shouldWindDown($soFar);
        }

        ++$this->refusedLooks;

        return $watcher->shouldWindDownSeeingNothing();
    }
}
