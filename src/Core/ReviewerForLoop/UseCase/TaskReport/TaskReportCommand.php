<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\UseCase\TaskReport;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\ReviewerForLoop\Domain\TaskOutcomes;
use Intakt\Core\ReviewerForLoop\Domain\TaskReport;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerTaskReport;
use Intakt\Core\ReviewerForLoop\Infrastructure\RecordedMoment;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:reviewer-for-loop:task-report', description: 'Print the week\'s builds, send-backs and hand-overs by cause of each task Intakt built in a project, from the ledger')]
final readonly class TaskReportCommand
{
    public function __construct(
        private LedgerTaskReport $reports,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The project, as named in the configuration')]
        string $project,
        #[Option('End of the week as a moment with offset, for example 2026-11-09T00:00:00Z; the week is the seven days before it (default: now)')]
        ?string $until = null,
    ): int {
        $end = null === $until ? $this->clock->now()->setTimezone(new DateTimeZone('UTC')) : RecordedMoment::parse($until);
        if (!$end instanceof DateTimeImmutable) {
            $io->error(sprintf('Cannot read the end of the week %s.', $until));

            return Command::INVALID;
        }

        $this->print($io, $project, $this->reports->of($project, Week::endingAt($end)));

        return Command::SUCCESS;
    }

    private function print(SymfonyStyle $io, string $project, TaskReport $report): void
    {
        $tasks = $report->tasks();
        $io->writeln(sprintf('Tasks of project %s, week from %s to %s', $project, $report->week->from->format(RecordedMoment::FORMAT), $report->week->until->format(RecordedMoment::FORMAT)), OutputInterface::OUTPUT_RAW);

        if ([] === $tasks) {
            $io->writeln('No build, send-back or hand-over of a task is recorded in this week.');

            return;
        }

        $io->table(['task', 'builds', 'send-backs', 'hand-overs by cause'], array_map(fn (TaskOutcomes $task): array => [
            '#'.$task->task,
            $task->builds,
            $task->sendBacks,
            $this->causes($task->handOversByCause),
        ], $tasks));

        $io->writeln(sprintf('tasks: %d; builds: %d; send-backs: %d; hand-overs: %d', count($tasks), $report->builds(), $report->sendBacks(), array_sum($report->handOversByCause())));
        $io->writeln(sprintf('hand-overs by cause: %s', $this->causes($report->handOversByCause())));
    }

    /**
     * @param array<string, int> $handOversByCause
     */
    private function causes(array $handOversByCause): string
    {
        return [] === $handOversByCause ? 'none' : implode(', ', array_map(static fn (string $cause, int $count): string => sprintf('%s %d', $cause, $count), array_keys($handOversByCause), $handOversByCause));
    }
}
