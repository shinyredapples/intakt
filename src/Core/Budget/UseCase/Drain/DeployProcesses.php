<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// Known limit: a descendant that starts a session of its own and also clears its environment is neither in the launch's process group nor marked, so it is not tracked.
final readonly class DeployProcesses
{
    private const string MARK = 'INTAKT_DEPLOY_MARK';

    private const float POLL_SECONDS = 0.05;

    private const float GRACE_SECONDS = 2.0;

    private const float KILL_SECONDS = 2.0;

    public function __construct(
        #[Autowire(service: MonotonicClock::class)]
        private ClockInterface $clock,
    ) {
    }

    // The command is literal arguments, never a shell line, so no word of it is interpreted.
    /**
     * @param non-empty-list<string> $command
     * @param Closure(): bool        $stopRequested
     */
    #[NoDiscard]
    public function run(array $command, Closure $stopRequested): DeployEnd
    {
        if (!$this->canBeLaunched($command[0])) {
            return DeployEnd::LaunchFailed;
        }

        $mark = bin2hex(random_bytes(16));
        // `--` keeps a command whose first word starts with a dash from being read as a setsid option.
        $process = new Process(['setsid', '--', ...$command], null, [self::MARK => $mark]);
        $process->start();
        // setsid execs in place for a child that leads no group, so its pid is the group id; read before the command can be waited on, so a leader that exits at once still leaves its group tracked.
        $group = (int) $process->getPid();

        $end = $this->waitForTheEnd($process, $stopRequested);

        return $this->cleanUp($group, $mark) ? $end : DeployEnd::NotCleanedUp;
    }

    private function canBeLaunched(string $program): bool
    {
        if (str_contains($program, '/')) {
            return is_file($program) && is_executable($program);
        }

        return null !== new ExecutableFinder()->find($program);
    }

    /**
     * @param Closure(): bool $stopRequested
     */
    private function waitForTheEnd(Process $process, Closure $stopRequested): DeployEnd
    {
        while ($process->isRunning()) {
            if ($stopRequested()) {
                return DeployEnd::Stopped;
            }

            $this->clock->sleep(self::POLL_SECONDS);
        }

        return 0 === $process->getExitCode() ? DeployEnd::Succeeded : DeployEnd::Failed;
    }

    // Asked politely first and killed after, because a deploy may need to flush; true only once none is left, a zombie counting as gone.
    private function cleanUp(int $group, string $mark): bool
    {
        if (!$this->stopAll($group, $mark, SIGTERM)) {
            return $this->stopAll($group, $mark, SIGKILL);
        }

        return true;
    }

    private function stopAll(int $group, string $mark, int $signal): bool
    {
        $seconds = SIGKILL === $signal ? self::KILL_SECONDS : self::GRACE_SECONDS;
        $deadline = $this->clock->now()->modify(sprintf('+%d milliseconds', (int) ($seconds * 1000)));

        while (true) {
            $alive = $this->alive($group, $mark);

            if ([] === $alive) {
                return true;
            }

            if ($this->clock->now() >= $deadline) {
                return false;
            }

            posix_kill(-$group, $signal);

            foreach ($alive as $pid) {
                posix_kill($pid, $signal);
            }

            $this->clock->sleep(self::POLL_SECONDS);
        }
    }

    /**
     * @return list<int>
     */
    private function alive(int $group, string $mark): array
    {
        $alive = [];

        $directories = glob('/proc/[0-9]*', GLOB_ONLYDIR);

        foreach (false === $directories ? [] : $directories as $directory) {
            $pid = (int) basename($directory);

            if ($this->isTracked($pid, $group, $mark)) {
                $alive[] = $pid;
            }
        }

        return $alive;
    }

    private function isTracked(int $pid, int $group, string $mark): bool
    {
        $stat = @file_get_contents(sprintf('/proc/%d/stat', $pid));

        // The command name may hold spaces and parentheses, so the fields are read after its last parenthesis.
        if (false === $stat || false === ($end = strrpos($stat, ')'))) {
            return false;
        }

        $fields = explode(' ', substr($stat, $end + 2));

        if ('Z' === $fields[0]) {
            return false;
        }

        if ((int) $fields[2] === $group) {
            return true;
        }

        $environment = @file_get_contents(sprintf('/proc/%d/environ', $pid));

        return false !== $environment && str_contains($environment, self::MARK.'='.$mark."\0");
    }
}
