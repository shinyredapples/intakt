<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Process\Process;

// What one deploy tells the owner at the terminal; built for each run, because it prints to that run's output.
#[Exclude]
final readonly class DeployReport
{
    public function __construct(private SymfonyStyle $io)
    {
    }

    public function waitingForIdle(int $hours): void
    {
        $this->io->writeln(sprintf('Drained for this deploy: no build starts and no approved head merges. Waiting until no build runs, for at most %d hours; Ctrl-C ends the wait and lifts the drain, but a killed deploy leaves it until intakt:undrain.', $hours));
    }

    public function commandStarts(): void
    {
        $this->io->writeln('No build runs, and new review rounds wait too. Running the command; if this deploy is stopped from here on, its drain stays until intakt:undrain.');
    }

    // Raw, because the command's output is not Intakt's and a tag in it must reach the owner as it was written.
    public function passOn(string $type, string $output): void
    {
        $target = Process::ERR === $type ? $this->io->getErrorStyle() : $this->io;
        $target->write($output, false, OutputInterface::OUTPUT_RAW);
    }

    public function commandMayStillRun(DeployRun $run): void
    {
        $this->io->error(sprintf('Something the deploy\'s command started may still run (process group %d, or a process with %s in its environment), or Intakt could not tell. The drain stays and reviews wait: check the processes and whether the command did its work, then lift the drain with intakt:undrain.', $run->group ?? 0, DeployProcesses::MARKER));
    }

    public function commandEnded(DeployEnd $end): void
    {
        if (DeployEnd::Succeeded === $end) {
            $this->io->success('The deploy\'s command succeeded.');

            return;
        }

        $this->io->error('The deploy\'s command failed: it could not be started, was ended by a signal or did not exit with 0.');
    }

    public function commandNotStarted(IdleWaitEnd $end, int $hours): void
    {
        $this->io->error(IdleWaitEnd::Stopped === $end
            ? 'The deploy was stopped while it waited for running builds, so its command did not start.'
            : sprintf('A build still ran after %d hours, so the deploy\'s command did not start.', $hours));
    }

    public function undrained(): void
    {
        $this->io->writeln('Undrained: the deploy\'s drain is lifted. A pause or a hold Intakt placed itself stays in effect until it ends.');
    }

    public function drainWasNoLongerInEffect(): void
    {
        $this->io->error('The deploy\'s drain was no longer in effect when it was to be lifted: it or its mark was changed by hand, so builds may have started during the deploy. If a drain is still in effect, intakt:undrain lifts it.');
    }

    public function drainMayStay(): void
    {
        $this->io->warning('The deploy ended early, so its drain may still be in effect. Once nothing it started runs any more, lift it with intakt:undrain.');
    }
}
