<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// The command runs in a session of its own (setsid), whose leader records the group id first, and carries a mark in its environment, so its processes can be ended before the drain ends (MarkedProcesses).
final readonly class DeployProcesses
{
    private const float POLL_SECONDS = 0.1;

    // Ten seconds, because a container engine gives a stopped container as long to end on SIGTERM before it kills it.
    private const string TERMINATE_WAIT = '+10 seconds';

    private const string KILL_WAIT = '+5 seconds';

    // Run by the session leader setsid starts: it writes its own pid, which is the group id, then becomes the command, so the group is on record before the command can exit. Plain exec, because env would read a first word such as RELEASE=production as an assignment, print the environment and run nothing.
    private const string WRITE_THE_GROUP_THEN_EXEC = 'printf "%s" "$$" > "$1" && shift && exec "$@"';

    // The table is another folder only in tests, which stand in a process the deploy cannot end.
    public function __construct(
        private ClockInterface $clock,
        private DeployStop $stop,
        private Filesystem $files = new Filesystem(),
        private ExecutableFinder $programs = new ExecutableFinder(),
        private string $table = MarkedProcesses::TABLE,
    ) {
    }

    /**
     * @param non-empty-list<string> $command
     */
    public function run(array $command, DateTimeImmutable $deadline, SymfonyStyle $io): DeployRun
    {
        $mark = bin2hex(random_bytes(16));
        $first = $command[0];
        $program = $this->programOf($first);
        if (null === $program) {
            return new DeployRun(DeployEnd::NotStarted, failure: sprintf('no program named "%s" was found on the PATH', $first));
        }

        // Read once before the launch, because a deploy whose processes cannot be found could never show that they ended.
        try {
            new MarkedProcesses(null, $mark, $this->table)->remaining();
            $groupFile = $this->files->tempnam(sys_get_temp_dir(), 'intakt-deploy-group-');
        } catch (ProcessesUnreadable|IOException $failure) {
            return new DeployRun(DeployEnd::NotStarted, failure: $failure->getMessage());
        }

        try {
            return $this->runInItsOwnSession([$program, ...array_slice($command, 1)], $mark, $groupFile, $deadline, $io);
        } finally {
            $this->files->remove($groupFile);
        }
    }

    /**
     * @param non-empty-list<string> $command
     */
    private function runInItsOwnSession(array $command, string $mark, string $groupFile, DateTimeImmutable $deadline, SymfonyStyle $io): DeployRun
    {
        // "--" after setsid, so a word of the command is never read as one of its options. No time limit of the process's own, because the supervision below ends it at the deadline together with every process it started.
        $process = new Process(['setsid', '--', 'sh', '-c', self::WRITE_THE_GROUP_THEN_EXEC, 'intakt-deploy', $groupFile, ...$command], null, [MarkedProcesses::MARK => $mark], null, null);

        try {
            $process->start(static function (string $type, string $output) use ($io): void {
                (Process::ERR === $type ? $io->getErrorStyle() : $io)->write($output, false, OutputInterface::OUTPUT_RAW);
            });
        } catch (ProcessStartFailedException $failure) {
            return new DeployRun(DeployEnd::NotStarted, failure: $failure->getMessage());
        }

        $end = $this->superviseUntilEnd($process, $deadline);
        $survivors = $this->endEveryProcessOf(new MarkedProcesses($this->groupOf($process, $groupFile), $mark, $this->table), $process);
        // Asked again after the cleanup, because a stop requested while it waited for the processes to end wins over how the command itself ended.
        $end = null === $this->stop->signal() ? $end : DeployEnd::Stopped;

        return null === $survivors
            ? new DeployRun($end, $process->getExitCode(), unconfirmed: true)
            : new DeployRun($end, $process->getExitCode(), survivors: $survivors);
    }

    // A first word that starts with a dash is turned into one exec cannot read as an option, because the exec of some shells, dash among them, takes no "--": a path gets "./" in front, a bare name becomes its place on the PATH.
    private function programOf(string $first): ?string
    {
        if (!str_starts_with($first, '-')) {
            return $first;
        }

        return str_contains($first, '/') ? './'.$first : $this->programs->find($first);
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

    // Read from the file the session leader wrote before it ran the command, because getPid() is null once a leader that exited at once was reaped, while a child it left keeps the group.
    private function groupOf(Process $process, string $groupFile): ?int
    {
        $written = @file_get_contents($groupFile);
        if (false !== $written && 1 === preg_match('/^[1-9][0-9]*$/', trim($written))) {
            return (int) trim($written);
        }

        return $process->getPid();
    }

    // Also after a command that ended by itself, because a process it left behind would otherwise outlive the drain. Null when the process table could not be read, so nobody can tell whether the processes ended.
    /**
     * @return ?list<int>
     */
    private function endEveryProcessOf(MarkedProcesses $processes, Process $process): ?array
    {
        try {
            $processes->signal(SIGTERM);
            if ([] === $this->waitUntilGone($processes, $process, self::TERMINATE_WAIT)) {
                return [];
            }

            $processes->signal(SIGKILL);

            return $this->waitUntilGone($processes, $process, self::KILL_WAIT);
        } catch (ProcessesUnreadable) {
            return null;
        }
    }

    /**
     * @return list<int>
     *
     * @throws ProcessesUnreadable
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
