<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// The command runs in a session of its own (MarkedProcesses::session()), so its processes can be ended before the drain ends. Once the command was launched, run() returns instead of throwing, so its caller knows that an exception means no process of the deploy runs.
final readonly class DeployProcesses
{
    private const float POLL_SECONDS = 0.1;

    // Ten seconds, because a container engine gives a stopped container as long to end on SIGTERM before it kills it.
    private const string TERMINATE_WAIT = '+10 seconds';

    private const string KILL_WAIT = '+5 seconds';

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
        $program = $this->programOf($command[0]);
        if (null === $program) {
            return new DeployRun(DeployEnd::NotStarted, failure: sprintf('no program named "%s" was found on the PATH', $command[0]));
        }

        try {
            $groupFile = $this->files->tempnam(sys_get_temp_dir(), 'intakt-deploy-group-');
        } catch (IOException $failure) {
            return new DeployRun(DeployEnd::NotStarted, failure: $failure->getMessage());
        }

        $processes = new MarkedProcesses($groupFile, bin2hex(random_bytes(16)), $this->table);

        try {
            // Read once before the launch, because a deploy whose processes cannot be found could never show that they ended.
            $processes->remaining();
            $process = $processes->session([$program, ...array_slice($command, 1)]);
            $process->start(static function (string $type, string $output) use ($io): void {
                (Process::ERR === $type ? $io->getErrorStyle() : $io)->write($output, false, OutputInterface::OUTPUT_RAW);
            });

            return $this->superviseAndEnd($process, $processes, $deadline);
        } catch (ProcessesUnreadable|ProcessStartFailedException $failure) {
            return new DeployRun(DeployEnd::NotStarted, failure: $failure->getMessage());
        } finally {
            $this->files->remove($groupFile);
        }
    }

    // A first word that starts with a dash is turned into one exec cannot read as an option, because the exec of some shells, dash among them, takes no "--": a path gets "./" in front, a bare name becomes its place on the PATH.
    private function programOf(string $first): ?string
    {
        if (!str_starts_with($first, '-')) {
            return $first;
        }

        return str_contains($first, '/') ? './'.$first : $this->programs->find($first);
    }

    // A failure of Process after the launch leaves the run unconfirmed, because a process of the deploy may still run.
    private function superviseAndEnd(Process $process, MarkedProcesses $processes, DateTimeImmutable $deadline): DeployRun
    {
        try {
            $end = $this->superviseUntilEnd($process, $deadline);
            $survivors = $this->endEveryProcessOf($processes, $process);
        } catch (ExceptionInterface $failure) {
            return new DeployRun(
                DeployEnd::Ran,
                failure: $failure->getMessage(),
                unconfirmed: true,
            );
        }

        // Asked again after the cleanup, because a stop requested while it waited for the processes to end wins over how the command itself ended.
        $end = null === $this->stop->signal() ? $end : DeployEnd::Stopped;

        return null === $survivors
            ? new DeployRun(
                $end,
                $process->getExitCode(),
                failure: ProcessesUnreadable::in($this->table)->getMessage(),
                unconfirmed: true,
            )
            : new DeployRun($end, $process->getExitCode(), survivors: $survivors);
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
