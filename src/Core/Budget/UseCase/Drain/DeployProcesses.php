<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

// The command runs in a session of its own (setsid) and carries a mark in its environment, so its process group and every process that kept the mark can be ended before the drain ends; one that both leaves the session and clears its environment cannot be found (a known limit, decided in #4717).
final readonly class DeployProcesses
{
    public const string MARK = 'INTAKT_DEPLOY_MARK';

    private const float POLL_SECONDS = 0.1;

    // Ten seconds to end on SIGTERM, as a container engine gives a stopped container, then SIGKILL.
    private const string TERMINATE_WAIT = '+10 seconds';

    private const string KILL_WAIT = '+5 seconds';

    public function __construct(
        private ClockInterface $clock,
        private DeployStop $stop,
    ) {
    }

    /**
     * @param list<string> $command
     */
    public function run(array $command, DateTimeImmutable $deadline, SymfonyStyle $io): DeployRun
    {
        $mark = bin2hex(random_bytes(16));
        // No time limit of the process's own, because the supervision below ends it at the deadline together with every process it started.
        $process = new Process(['setsid', ...$command], null, [self::MARK => $mark], null, null);

        try {
            $process->start(static function (string $type, string $output) use ($io): void {
                (Process::ERR === $type ? $io->getErrorStyle() : $io)->write($output, false, OutputInterface::OUTPUT_RAW);
            });
        } catch (ProcessStartFailedException $failure) {
            return new DeployRun(DeployEnd::NotStarted, failure: $failure->getMessage());
        }

        // Null when the command ended at once; its group is then found by the mark alone, and 0 must never reach posix_kill(), which would signal this process's own group.
        $group = $process->getPid();
        $end = $this->superviseUntilEnd($process, $deadline);
        $survivors = $this->endEveryProcessOf($group, $mark, $process);

        return new DeployRun($end, $process->getExitCode(), survivors: $survivors);
    }

    private function superviseUntilEnd(Process $process, DateTimeImmutable $deadline): DeployEnd
    {
        while ($process->isRunning()) {
            if (null !== $this->stop->signal()) {
                return DeployEnd::Stopped;
            }

            if ($this->clock->now() >= $deadline) {
                return DeployEnd::OutOfTime;
            }

            $this->clock->sleep(self::POLL_SECONDS);
        }

        return DeployEnd::Ran;
    }

    // Also after a command that ended by itself, because a process it left behind would otherwise outlive the drain.
    /**
     * @return list<int>
     */
    private function endEveryProcessOf(?int $group, string $mark, Process $process): array
    {
        $this->signal($group, $mark, SIGTERM);
        if ([] === $this->waitUntilGone($group, $mark, $process, self::TERMINATE_WAIT)) {
            return [];
        }

        $this->signal($group, $mark, SIGKILL);

        return $this->waitUntilGone($group, $mark, $process, self::KILL_WAIT);
    }

    private function signal(?int $group, string $mark, int $signal): void
    {
        if (null !== $group && 0 < $group) {
            posix_kill(-$group, $signal);
        }

        foreach ($this->tracked($group, $mark) as $pid) {
            posix_kill($pid, $signal);
        }
    }

    /**
     * @return list<int>
     */
    private function waitUntilGone(?int $group, string $mark, Process $process, string $wait): array
    {
        $deadline = $this->clock->now()->modify($wait);

        // Asked whether it runs on every round, because that reaps the command itself, which would otherwise stay behind as a zombie of this process.
        while ($process->isRunning() || [] !== $this->tracked($group, $mark)) {
            if ($this->clock->now() >= $deadline) {
                return $this->tracked($group, $mark);
            }

            $this->clock->sleep(self::POLL_SECONDS);
        }

        return [];
    }

    // Read from /proc, because a process that left the command's group is found only by the mark in its environment. A zombie has ended and is left to whoever reaps it.
    /**
     * @return list<int>
     */
    private function tracked(?int $group, string $mark): array
    {
        $tracked = [];

        foreach (glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $folder) {
            $pid = (int) basename($folder);
            $stat = @file_get_contents($folder.'/stat');

            if (false === $stat || getmypid() === $pid) {
                continue;
            }

            // After the last parenthesis, because the command name inside them may hold spaces and parentheses.
            [$state, , $processGroup] = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));

            if (!in_array($state, ['Z', 'X'], true) && ((int) $processGroup === $group || $this->carries($folder, $mark))) {
                $tracked[] = $pid;
            }
        }

        return $tracked;
    }

    private function carries(string $folder, string $mark): bool
    {
        $environment = @file_get_contents($folder.'/environ');

        return false !== $environment && in_array(self::MARK.'='.$mark, explode("\0", $environment), true);
    }
}
