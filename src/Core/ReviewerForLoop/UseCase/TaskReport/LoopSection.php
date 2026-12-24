<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\UseCase\TaskReport;

use Intakt\Core\ReviewerForLoop\Domain\LoopTaskOutcomes;
use Intakt\Core\ReviewerForLoop\Domain\LoopTaskReport;
use Intakt\Core\ReviewerForLoop\Domain\MergedTasks;
use Intakt\Core\ReviewerForLoop\Domain\RecordedCount;
use Intakt\Core\ReviewerForLoop\Domain\TaskReport;
use Symfony\Component\Console\Style\SymfonyStyle;

final readonly class LoopSection
{
    private const string NOT_RECORDED = 'not recorded';

    public function print(SymfonyStyle $io, TaskReport $intakt, LoopTaskReport $loop): void
    {
        $io->newLine();
        $io->writeln('Tasks of the other loop, same week');
        $this->printTasks($io, $loop->tasks());
        $this->printBothSides($io, $intakt, $loop);
        $this->printWhatIsLeftOut($io, $loop);
    }

    /**
     * @param list<LoopTaskOutcomes> $tasks
     */
    private function printTasks(SymfonyStyle $io, array $tasks): void
    {
        if ([] === $tasks) {
            $io->writeln('No pull request of a task was opened, sent back or merged in this week.');
            $io->newLine();

            return;
        }

        $io->table(['task', 'builds', 'send-backs', 'cycles to merge'], array_map(fn (LoopTaskOutcomes $task): array => [
            '#'.$task->task,
            $this->inWords($task->builds),
            $this->inWords($task->sendBacks),
            $task->cycles instanceof RecordedCount ? $this->inWords($task->cycles) : '-',
        ], $tasks));
    }

    private function inWords(RecordedCount $count): string
    {
        return match (true) {
            null === $count->count => self::NOT_RECORDED,
            $count->complete => (string) $count->count,
            default => 'at least '.$count->count,
        };
    }

    private function printBothSides(SymfonyStyle $io, TaskReport $intakt, LoopTaskReport $loop): void
    {
        $io->writeln('Intakt and the other loop');
        $io->table(['measure', 'Intakt', 'other loop'], [
            ['tasks', count($intakt->tasks()), count($loop->tasks())],
            ['builds', $intakt->builds(), $this->inWords($loop->builds())],
            ['send-backs', $intakt->sendBacks(), $this->inWords($loop->sendBacks())],
            ['merged tasks', $intakt->merged->count(), $loop->mergedTasks() ?? self::NOT_RECORDED],
            ['cycles to merge per merged task', $this->cyclesPerTask($intakt->merged), $this->cyclesPerLoopTask($loop)],
        ]);
    }

    private function cyclesPerTask(MergedTasks $merged): string
    {
        $cycles = $merged->cyclesPerTask();

        return null === $cycles ? '-' : sprintf('%.1f', $cycles);
    }

    // Rounded down for a minimum, because rounding up would promise more than is known.
    private function cyclesPerLoopTask(LoopTaskReport $loop): string
    {
        $merged = $loop->mergedTasks();
        $cycles = $loop->cycles();

        return match (true) {
            0 === $merged => '-',
            null === $merged || null === $cycles->count => self::NOT_RECORDED,
            $cycles->complete => sprintf('%.1f', $cycles->count / $merged),
            default => sprintf('at least %.1f', intdiv(10 * $cycles->count, $merged) / 10),
        };
    }

    private function printWhatIsLeftOut(SymfonyStyle $io, LoopTaskReport $loop): void
    {
        $io->writeln('The other loop\'s send-backs are the heads Intakt\'s review or a failed CI run sent back and a newer head followed. "not recorded" means that neither the ledger nor GitHub holds the figure.');

        if (0 < $loop->pullRequestsWithoutTask()) {
            $io->writeln(sprintf('pull requests of the other loop that close no issue, left out: %d', $loop->pullRequestsWithoutTask()));
        }

        if (!$loop->complete) {
            $io->writeln('GitHub lists more pull requests than this report reads, so the oldest ones are missing and the merged tasks cannot be told.');
        }
    }
}
