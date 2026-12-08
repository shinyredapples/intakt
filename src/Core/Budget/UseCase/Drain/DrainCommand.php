<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Lanes\Contract\ActiveBuilds;
use Intakt\Core\Review\Contract\ActiveReviews;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

#[AsCommand(name: 'intakt:drain', description: 'Start no new build; with --wait, wait until idle, run the command after -- and undrain')]
final readonly class DrainCommand
{
    public const int POLL_SECONDS = 5;
    // An hour, because a deploy that has not ended by then is stuck, and a drain left on stops all new work.
    public const int PROGRAM_SECONDS = 3600;

    public function __construct(
        private OwnerControls $controls,
        private ActiveBuilds $builds,
        private ActiveReviews $reviews,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $program
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Option('Wait until no build or review runs')] bool $wait = false,
        #[Argument('The command to run once idle, after --')] array $program = [],
    ): int {
        if ([] !== $program && !$wait) {
            $io->error('A command runs only once idle: add --wait.');

            return Command::FAILURE;
        }

        $started = $this->controls->drain();
        if (!$wait) {
            $io->success('Drained: no new work starts until intakt:undrain.');

            return Command::SUCCESS;
        }

        try {
            return $this->runWhenIdle($io, $program);
        } finally {
            // Only a drain this run started, because one the owner placed earlier is theirs to end.
            if ($started && [] !== $program) {
                $this->controls->undrain();
            }
        }
    }

    /**
     * @param list<string> $program
     */
    private function runWhenIdle(SymfonyStyle $io, array $program): int
    {
        $this->waitUntilIdle($io);
        if ([] === $program) {
            $io->success('Idle: drained and nothing runs.');

            return Command::SUCCESS;
        }

        try {
            return new Process($program)->setTimeout(self::PROGRAM_SECONDS)->run(static fn (string $type, string $output) => $io->write($output));
        } catch (ProcessTimedOutException) {
            $io->error('The command ran longer than an hour and was stopped.');

            return Command::FAILURE;
        }
    }

    private function waitUntilIdle(SymfonyStyle $io): void
    {
        while ($this->builds->count() + $this->reviews->count() > 0) {
            $io->writeln('Waiting: a build or a review still runs.', SymfonyStyle::VERBOSITY_VERBOSE);
            $this->clock->sleep(self::POLL_SECONDS);
        }
    }
}
