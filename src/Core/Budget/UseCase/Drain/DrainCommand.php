<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Domain\OwnerHoldEndRefused;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:drain', description: 'Drain the whole install until a time: free build slots take no task and the Budget guard refuses a merge it is asked about (only replays ask it so far), while running builds finish and reviews go on; with --wait -- <command>, run a deploy under a drain once nothing runs')]
final readonly class DrainCommand implements SignalableCommandInterface
{
    private const int SIGNAL_EXIT_BASE = 128;

    public function __construct(
        private OwnerHolds $holds,
        private OwnerHoldEnd $ends,
        private DrainedDeploy $deploy,
        private DeployStop $stop,
        private DeployOwnership $ownership,
    ) {
    }

    // The end is required without --wait, because every owner control carries an expiry; undrain ends it early.
    public function __invoke(SymfonyStyle $io, #[MapInput] DrainInput $input, InputInterface $given): int
    {
        if ($input->wait) {
            return $this->deploy($io, $input->deployCommandAfterTheSeparator($given));
        }

        if (null === $input->until || [] !== $input->words) {
            $io->error('Give one end, such as "+2 hours" or 2026-12-09T08:00. A command needs --wait: intakt:drain --wait -- <command>.');

            return Command::FAILURE;
        }

        return $this->drainUntil($io, $input->until);
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return SignalRegistry::isSupported() ? [SIGINT, SIGTERM, SIGHUP] : [];
    }

    // False, so the console does not exit: the deploy sees the request, ends its command's processes and lifts its drain, then exits with the signal's code.
    public function handleSignal(int $signal, mixed $previousExitCode = 0): int|false
    {
        $this->stop->request($signal);

        return false;
    }

    /**
     * @param list<string> $command
     */
    private function deploy(SymfonyStyle $io, array $command): int
    {
        if ([] === $command) {
            $io->error('Name the deploy command after --, with nothing between --wait and --, such as: intakt:drain --wait -- ./deploy.sh. Nothing was drained.');

            return Command::FAILURE;
        }

        try {
            $run = $this->deploy->run($command, $io);
        } catch (DeployInProgress|DeployLockUnreadable $refused) {
            $io->error(OutputFormatter::escape($refused->getMessage()));

            return Command::FAILURE;
        }

        return $this->report($io, $run);
    }

    private function drainUntil(SymfonyStyle $io, string $until): int
    {
        try {
            $end = $this->ends->read(SharedHold::Drain, $until);
        } catch (OwnerHoldEndRefused $refused) {
            $io->error(OutputFormatter::escape($refused->getMessage()));

            return Command::FAILURE;
        }

        // Under the deploy lock, so a running deploy's drain is never replaced by one its cleanup would then lift; refused like intakt:undrain while a deploy runs.
        try {
            $this->ownership->whileOwned(function () use ($end): void {
                $this->holds->place(SharedHold::Drain, $end);
            });
        } catch (DeployInProgress|DeployLockUnreadable $refused) {
            $io->error(OutputFormatter::escape($refused->getMessage()));

            return Command::FAILURE;
        }

        $io->success(sprintf('Draining until %s UTC: free build slots take no task and the Budget guard refuses a merge it is asked about (only replays ask it so far), while running builds finish and reviews go on. intakt:undrain ends it early.', $end->format('Y-m-d H:i:s')));

        return Command::SUCCESS;
    }

    private function report(SymfonyStyle $io, DeployRun $run): int
    {
        if ([] !== $run->survivors) {
            $io->error(sprintf('Processes of the deploy still run after SIGKILL (%s), so the drain stays. Run intakt:undrain once they have ended.', implode(', ', $run->survivors)));

            return Command::FAILURE;
        }

        if ($run->unconfirmed) {
            $io->error(sprintf('Intakt could not confirm that every process of the deploy ended (%s), so the drain stays. Run intakt:undrain once they have ended.', OutputFormatter::escape($run->failure)));

            return Command::FAILURE;
        }

        return match ($run->end) {
            DeployEnd::Ran => $this->ran($io, $run->exitCode ?? Command::FAILURE),
            DeployEnd::NotStarted => $this->failed($io, sprintf('The deploy command could not start: %s.', OutputFormatter::escape(rtrim($run->failure, '.')))),
            DeployEnd::OutOfTime => $this->failed($io, 'The deploy ran out of time before its drain would end: it waited for an idle install, or its command ran, until a minute before that end, and was stopped with every process it started.'),
            DeployEnd::Stopped => $this->stopped($io),
        };
    }

    private function ran(SymfonyStyle $io, int $exitCode): int
    {
        if (Command::SUCCESS === $exitCode) {
            $io->success('The deploy command succeeded and every process it started has ended. The deploy\'s drain is lifted.');

            return Command::SUCCESS;
        }

        $io->error(sprintf('The deploy command exited with %d. Every process it started has ended and the deploy\'s drain is lifted.', $exitCode));

        return $exitCode;
    }

    private function failed(SymfonyStyle $io, string $why): int
    {
        $io->error($why.' The deploy\'s drain is lifted.');

        return Command::FAILURE;
    }

    private function stopped(SymfonyStyle $io): int
    {
        $signal = $this->stop->signal() ?? SIGTERM;
        $io->error(sprintf('The deploy was stopped by signal %d: every process it started has ended and the deploy\'s drain is lifted.', $signal));

        return self::SIGNAL_EXIT_BASE + $signal;
    }
}
