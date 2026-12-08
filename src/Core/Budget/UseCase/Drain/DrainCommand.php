<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\Contract\DeployDrain;
use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Lanes\Contract\ActiveBuilds;
use Intakt\Core\Review\Contract\ActiveReviews;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'intakt:drain', description: 'Start no new build; with --wait, wait until idle, run the command after -- and end the drain it placed')]
final readonly class DrainCommand
{
    public const int POLL_SECONDS = 5;
    // An hour each, because a wait or a deploy that has not ended by then is stuck, and a drain left on stops all new work.
    public const int WAIT_SECONDS = 3600;
    public const int PROGRAM_SECONDS = 3600;

    public function __construct(
        private OwnerControls $controls,
        private ActiveBuilds $builds,
        private ActiveReviews $reviews,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] DrainInput $input): int
    {
        $program = $input->program;
        if ([] !== $program && !$input->wait) {
            $io->error('A command runs only once idle: add --wait.');

            return Command::FAILURE;
        }

        if ([] !== $program) {
            return $this->deploy($io, $program);
        }

        $started = $this->controls->drain();
        $io->success($started ? 'Drained: no new build starts until intakt:undrain.' : 'Already drained: no new build starts until intakt:undrain.');
        if (!$input->wait) {
            return Command::SUCCESS;
        }

        if (!$this->waitUntilIdle($io)) {
            return Command::FAILURE;
        }

        $io->success('Idle: no build slot holds a task and no reviewer runs.');

        return Command::SUCCESS;
    }

    // Its own drain, ending by itself after the longest wait and run, because the deploy may replace the process running this command.
    /**
     * @param non-empty-list<string> $program
     */
    private function deploy(SymfonyStyle $io, array $program): int
    {
        $deploy = $this->controls->drainForDeploy(self::WAIT_SECONDS + self::PROGRAM_SECONDS);
        if (!$deploy instanceof DeployDrain) {
            $io->error('Another deploy still waits or runs, so the command did not run.');

            return Command::FAILURE;
        }

        try {
            return $this->runWhenIdle($io, $program, $deploy);
        } finally {
            $this->controls->endDeploy($deploy);
        }
    }

    // The command's time limit ends with the drain at the latest, so it never runs once builds and reviewers may start again.
    /**
     * @param non-empty-list<string> $program
     */
    private function runWhenIdle(SymfonyStyle $io, array $program, DeployDrain $deploy): int
    {
        if (!$this->waitUntilIdle($io)) {
            $io->error('The command did not run.');

            return Command::FAILURE;
        }

        $left = min(self::PROGRAM_SECONDS, $deploy->until->getTimestamp() - $this->clock->now()->getTimestamp());
        if ($left <= 0) {
            $io->error('The deploy\'s drain has ended, so the command did not run.');

            return Command::FAILURE;
        }

        $process = new Process(['setsid', '--wait', ...$program])->setTimeout($left);
        $process->start(static fn (string $type, string $output) => $io->write($output));
        $group = $process->getPid();

        try {
            return $process->wait();
        } catch (ProcessTimedOutException) {
            $this->stopGroup($group);
            $io->error(sprintf('The command ran past the time left of its drain (%d s) and was stopped.', $left));

            return Command::FAILURE;
        }
    }

    // The whole group, because a process the command started outlives the command's own stop and would go on deploying once the drain is released.
    private function stopGroup(?int $group): void
    {
        if (null !== $group) {
            posix_kill(-$group, SIGKILL);
        }
    }

    // Bounded, because a slot or a reviewer row a crash left occupied would otherwise keep the wait going for good.
    private function waitUntilIdle(SymfonyStyle $io): bool
    {
        $deadline = $this->clock->now()->getTimestamp() + self::WAIT_SECONDS;
        while ($this->builds->count() + $this->reviews->count() > 0) {
            if ($this->clock->now()->getTimestamp() >= $deadline) {
                $io->error('Still not idle after an hour: a build or a review still runs.');

                return false;
            }

            $io->writeln('Waiting: a build or a review still runs.', SymfonyStyle::VERBOSITY_VERBOSE);
            $this->clock->sleep(self::POLL_SECONDS);
        }

        return true;
    }
}
