<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\UseCase\CheckTierClis;

use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

// Run by docker/entrypoint.sh before any worker, because a missing CLI is a setup error that would otherwise show only as failed calls once a round reaches the tier (#4713).
#[AsCommand(name: 'intakt:vendor:check-clis', description: 'Check that the claude and codex CLIs of every tier Intakt calls in its own process can run here, and fail naming the project and tier of each one that cannot')]
final readonly class CheckTierClisCommand
{
    public function __construct(
        private InProcessTierCalls $calls,
        private LocalClis $clis,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     */
    public function __invoke(SymfonyStyle $io): int
    {
        $calls = $this->calls->all();
        $runnable = $this->runnableClis($calls);
        $failures = array_values(array_filter($calls, static fn (LocalTierCall $call): bool => !$runnable[$call->cli]));

        if ([] !== $failures) {
            $io->error(array_map(static fn (LocalTierCall $call): string => $call->failure(), $failures));

            return Command::FAILURE;
        }

        $io->writeln(sprintf('Checked in Intakt\'s own process: %s.', [] === $runnable ? 'no tier calls a CLI here' : implode(', ', array_map(static fn (string $cli): string => '"'.$cli.'" runs', array_keys($runnable)))));

        return Command::SUCCESS;
    }

    // Each CLI runs once, so a start whose tiers call it many times waits for one run only.
    /**
     * @param list<LocalTierCall> $calls
     *
     * @return array<string, bool>
     */
    private function runnableClis(array $calls): array
    {
        $runnable = [];

        foreach ($calls as $call) {
            $runnable[$call->cli] ??= $this->clis->runs($call->cli);
        }

        return $runnable;
    }
}
