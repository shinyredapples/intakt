<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Intakt\Core\Review\Contract\ReviewProgress;
use Intakt\Core\Review\Contract\RoundProgress;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Prints a line only when it changed, because the round is polled every second; excluded because the command builds it per run.
#[Exclude]
final class PrintedProgress implements ReviewProgress
{
    private string $printed = '';

    public function __construct(private readonly OutputInterface $output)
    {
    }

    public function reached(RoundProgress $progress): void
    {
        // Nothing is left to wait for once the round is judged, so the report follows at once.
        if ($progress->judged) {
            return;
        }

        $line = $this->lineFor($progress);

        if ($line === $this->printed) {
            return;
        }

        $this->printed = $line;
        // Escaped, because a role name comes from the project file and may hold characters the console reads as tags.
        $this->output->writeln(OutputFormatter::escape($line));
    }

    private function lineFor(RoundProgress $progress): string
    {
        if ($progress->reviewersFinished === $progress->reviewers) {
            return 'Every Code reviewer finished: the verdict step is next.';
        }

        return sprintf('Waiting for %s: %d of %d Code reviewers finished.', implode(', ', [...$progress->waitingOn]), $progress->reviewersFinished, $progress->reviewers);
    }
}
