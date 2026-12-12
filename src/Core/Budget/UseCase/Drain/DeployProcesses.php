<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

// The command runs in a session of its own (setsid), whose leader records the group id first, and carries a mark in its environment, so its processes can be ended before the drain ends (MarkedProcesses).
final readonly class DeployProcesses
{
    private const float POLL_SECONDS = 0.1;

    // Ten seconds, because a container engine gives a stopped container as long to end on SIGTERM before it kills it.
    private const string TERMINATE_WAIT = '+10 seconds';

    private const string KILL_WAIT = '+5 seconds';

    // Run by the session leader setsid starts: it writes its own pid, which is the group id, then becomes the command, so the group is on record before the command can exit.
    private const string WRITE_THE_GROUP_THEN_EXEC = 'printf "%s" "$$" > "$1" && shift && exec env -- "$@"';

    public function __construct(
        private ClockInterface $clock,
        private DeployStop $stop,
        private Filesystem $files = new Filesystem(),
    ) {
    }

    /**
     * @param list<string> $command
     */
    public function run(array $command, DateTimeImmutable $deadline, SymfonyStyle $io): DeployRun
    {
        $mark = bin2hex(random_bytes(16));
        $groupFile = $this->files->tempnam(sys_get_temp_dir(), 'intakt-deploy-group-');

        try {
            return $this->runMarked($command, $mark, $groupFile, $deadline, $io);
        } finally {
            $this->files->remove($groupFile);
        }
    }

    /**
     * @param list<string> $command
     */
    private function runMarked(array $command, string $mark, string $groupFile, DateTimeImmutable $deadline, SymfonyStyle $io): DeployRun
    {
        // "--" after setsid and env, because the exec builtin of some shells takes no "--", so a command whose first word starts with a dash is run, never read as an option. No time limit of the process's own, because the supervision below ends it at the deadline together with every process it started.
        $process = new Process(['setsid', '--', 'sh', '-c', self::WRITE_THE_GROUP_THEN_EXEC, 'intakt-deploy', $groupFile, ...$command], null, [MarkedProcesses::MARK => $mark], null, null);

        try {
            $process->start(static function (string $type, string $output) use ($io): void {
                (Process::ERR === $type ? $io->getErrorStyle() : $io)->write($output, false, OutputInterface::OUTPUT_RAW);
            });
        } catch (ProcessStartFailedException $failure) {
            return new DeployRun(DeployEnd::NotStarted, failure: $failure->getMessage());
        }

        $end = $this->superviseUntilEnd($process, $deadline);
        $survivors = $this->endEveryProcessOf(new MarkedProcesses($this->groupOf($process, $groupFile), $mark), $process);

        return new DeployRun($end, $process->getExitCode(), survivors: $survivors);
    }

    // Read from the file the session leader wrote before it ran the command, because getPid() is null once a leader that exited at once was reaped, while a child it left keeps the group.
    private function groupOf(Process $process, string $groupFile): ?int
    {
        $written = @file_get_contents($groupFile);
        if (false !== $written && 1 === preg_match('/^[1-9][0-9]*$/', trim($written))) {
            return (int) trim($written);
        }

        return $process->getPid();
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
    private function endEveryProcessOf(MarkedProcesses $processes, Process $process): array
    {
        $processes->signal(SIGTERM);
        if ([] === $this->waitUntilGone($processes, $process, self::TERMINATE_WAIT)) {
            return [];
        }

        $processes->signal(SIGKILL);

        return $this->waitUntilGone($processes, $process, self::KILL_WAIT);
    }

    /**
     * @return list<int>
     */
    private function waitUntilGone(MarkedProcesses $processes, Process $process, string $wait): array
    {
        $deadline = $this->clock->now()->modify($wait);

        // Asked whether it runs on every round, because that reaps the command itself, which would otherwise stay behind as a zombie of this process.
        while ($process->isRunning() || [] !== $processes->remaining()) {
            if ($this->clock->now() >= $deadline) {
                return $processes->remaining();
            }

            $this->clock->sleep(self::POLL_SECONDS);
        }

        return [];
    }
}
