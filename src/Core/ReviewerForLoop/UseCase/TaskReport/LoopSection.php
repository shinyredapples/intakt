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

    public function __construct(
        private FiguresInWords $figures,
    ) {
    }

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
            $io->writeln('No pull request of a task was opened, sent back, handed over or merged in this week.');
            $io->newLine();

            return;
        }

        $io->table(['task', 'builds', 'send-backs', 'hand-overs by cause', 'cycles to merge', 'tokens'], array_map(fn (LoopTaskOutcomes $task): array => [
            '#'.$task->task,
            $this->inWords($task->builds),
            $this->inWords($task->sendBacks),
            $this->causes($task->handOversByCause),
            $this->inWords($task->cycles),
            $this->inWords($task->tokens),
        ], $tasks));
    }

    private function inWords(?RecordedCount $count): string
    {
        return match (true) {
            !$count instanceof RecordedCount => FiguresInWords::NONE,
            null === $count->count => self::NOT_RECORDED,
            $count->complete => (string) $count->count,
            default => 'at least '.$count->count,
        };
    }

    // Never none and always a minimum, because what the loop itself handed over is in no row.
    /**
     * @param array<string, int> $handOversByCause
     */
    private function causes(array $handOversByCause): string
    {
        return [] === $handOversByCause ? self::NOT_RECORDED : 'at least '.$this->figures->causes($handOversByCause);
    }

    private function printBothSides(SymfonyStyle $io, TaskReport $intakt, LoopTaskReport $loop): void
    {
        $io->writeln('Intakt and the other loop');
        $io->table(['measure', 'Intakt', 'other loop'], [
            ['tasks', count($intakt->tasks()), count($loop->tasks())],
            ['builds', $intakt->builds(), $this->inWords($loop->builds())],
            ['send-backs', $intakt->sendBacks(), $this->inWords($loop->sendBacks())],
            ['hand-overs by cause', $this->figures->causes($intakt->handOversByCause()), $this->causes($loop->handOversByCause())],
            ['merged tasks', $intakt->merged->count(), $loop->mergedTasks() ?? self::NOT_RECORDED],
            ['cycles to merge per merged task', $this->cyclesPerTask($intakt->merged), $this->cyclesPerLoopTask($loop)],
            ['tokens per merged task', $this->figures->tokens($intakt->merged->tokensPerTask()), $this->inWords($loop->tokensPerTask())],
        ]);
    }

    private function cyclesPerTask(MergedTasks $merged): string
    {
        $cycles = $merged->cyclesPerTask();

        return null === $cycles ? FiguresInWords::NONE : sprintf('%.1f', $cycles);
    }

    // Rounded down for a minimum, because rounding up would promise more than is known.
    private function cyclesPerLoopTask(LoopTaskReport $loop): string
    {
        $merged = $loop->mergedTasks();
        $cycles = $loop->cycles();

        return match (true) {
            0 === $merged => FiguresInWords::NONE,
            null === $merged || null === $cycles->count => self::NOT_RECORDED,
            $cycles->complete => sprintf('%.1f', $cycles->count / $merged),
            default => sprintf('at least %.1f', intdiv(10 * $cycles->count, $merged) / 10),
        };
    }

    private function printWhatIsLeftOut(SymfonyStyle $io, LoopTaskReport $loop): void
    {
        $io->writeln('The other loop\'s send-backs are the heads Intakt\'s review or a failed CI run sent back and a newer head followed.');
        $io->writeln('Its hand-overs are those Intakt recorded on its pull requests, and its tokens those of Intakt\'s reviews that counted for it. What the loop itself handed over or used is not in them.');
        $io->writeln('"not recorded" means that this report finds the figure neither in the ledger nor in GitHub\'s list of pull requests.');

        if (0 < $loop->pullRequestsWithoutTask()) {
            $io->writeln(sprintf('pull requests of the other loop that close no issue, left out: %d', $loop->pullRequestsWithoutTask()));
        }

        if (!$loop->complete) {
            $io->writeln('GitHub lists more pull requests than this report reads, so the oldest ones are missing and the merged tasks cannot be told.');
        }
    }
}
