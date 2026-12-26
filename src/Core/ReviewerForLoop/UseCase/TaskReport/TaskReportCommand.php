<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\UseCase\TaskReport;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\ReviewerForLoop\Domain\LoopTaskReport;
use Intakt\Core\ReviewerForLoop\Domain\MergedTasks;
use Intakt\Core\ReviewerForLoop\Domain\TaskOutcomes;
use Intakt\Core\ReviewerForLoop\Domain\TaskReport;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerTaskReport;
use Intakt\Core\ReviewerForLoop\Infrastructure\LoopTasks;
use Intakt\Core\ReviewerForLoop\Infrastructure\RecordedMoment;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:reviewer-for-loop:task-report', description: 'Print the week\'s builds, send-backs, hand-overs by cause, cycles to merge and tokens of each task Intakt built in a project, from the ledger and the forge, and with --loop another loop\'s beside them')]
final readonly class TaskReportCommand
{
    public function __construct(
        private LedgerTaskReport $reports,
        private LoopTasks $loopTasks,
        private LoopSection $loopSection,
        private FiguresInWords $figures,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] TaskReportInput $input): int
    {
        $end = null === $input->until ? $this->clock->now()->setTimezone(new DateTimeZone('UTC')) : RecordedMoment::parse($input->until);
        if (!$end instanceof DateTimeImmutable) {
            $io->error(sprintf('Cannot read the end of the week %s.', $input->until));

            return Command::INVALID;
        }

        // Refused, because a blank account would match no pull request and read as a loop that did nothing.
        if (null !== $input->loop && '' === trim($input->loop)) {
            $io->error('Name the account that opens the other loop\'s pull requests.');

            return Command::INVALID;
        }

        try {
            $report = $this->reports->of($input->project, Week::endingAt($end));
            $loop = null === $input->loop ? null : $this->loopTasks->of($input->project, trim($input->loop), $report->week);
        } catch (ForgeRateLimited) {
            // Without the failure's own message, because it names the reset time and this report shows none.
            $io->error('GitHub accepts no more reads for now, so the merges cannot be read. Run the report again later.');

            return Command::FAILURE;
        } catch (ForgeReadFailed $failure) {
            $io->error(sprintf('Cannot read which pull requests were merged: %s', $failure->getMessage()));

            return Command::FAILURE;
        }

        $this->print($io, $input->project, $report);

        if ($loop instanceof LoopTaskReport) {
            $this->loopSection->print($io, $report, $loop);
        }

        return Command::SUCCESS;
    }

    private function print(SymfonyStyle $io, string $project, TaskReport $report): void
    {
        $tasks = $report->tasks();
        $io->writeln(sprintf('Tasks of project %s, week from %s to %s', $project, $report->week->from->format(RecordedMoment::FORMAT), $report->week->until->format(RecordedMoment::FORMAT)), OutputInterface::OUTPUT_RAW);

        if ([] === $tasks) {
            $io->writeln('No build, send-back, hand-over or merge of a task falls in this week.');
        } else {
            $this->printTasks($io, $tasks, $report);
        }

        if (0 < $report->merged->pullRequestsNotFound) {
            $io->writeln(sprintf('pull requests not found in the project\'s repository, left out of the merges, cycles and review tokens: %d', $report->merged->pullRequestsNotFound));
        }
    }

    /**
     * @param list<TaskOutcomes> $tasks
     */
    private function printTasks(SymfonyStyle $io, array $tasks, TaskReport $report): void
    {
        $io->table(['task', 'builds', 'send-backs', 'hand-overs by cause', 'cycles to merge', 'tokens'], array_map(fn (TaskOutcomes $task): array => [
            '#'.$task->task,
            $task->builds,
            $task->sendBacks,
            $this->figures->causes($task->handOversByCause),
            $task->merged->cycles ?? FiguresInWords::NONE,
            $this->figures->tokens($task->merged?->tokens),
        ], $tasks));

        $io->writeln(sprintf('tasks: %d; builds: %d; send-backs: %d; hand-overs: %d', count($tasks), $report->builds(), $report->sendBacks(), array_sum($report->handOversByCause())));
        $io->writeln(sprintf('hand-overs by cause: %s', $this->figures->causes($report->handOversByCause())));
        $io->writeln($this->mergedLine($report->merged));
    }

    private function mergedLine(MergedTasks $merged): string
    {
        $cycles = $merged->cyclesPerTask();

        return sprintf('merged tasks: %d; cycles to merge per merged task: %s; tokens per merged task: %s', $merged->count(), null === $cycles ? FiguresInWords::NONE : sprintf('%.1f', $cycles), $this->figures->tokens($merged->tokensPerTask()));
    }
}
