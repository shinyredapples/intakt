<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ShowFlowReport;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\ParkedTask;
use Intakt\Core\Maintainer\Contract\HandOver;
use Intakt\Core\Maintainer\Contract\Holder;
use Intakt\Core\Maintainer\Contract\MaintainerServices;
use Intakt\Core\Maintainer\Contract\PriorityShare;
use Intakt\Core\Maintainer\Domain\FlowReport;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Plugin\WorkSource\Contract\Milestone;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskChange;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'intakt:maintainer:flow-report', description: 'Print the flow figures of a project: hand-overs by what they hold, overdue milestones with open work and the priority mix')]
final readonly class ShowFlowReportCommand
{
    private const string UNICODE_CONTROLS = '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u';

    public function __construct(
        private WorkSource $workSource,
        private ParkedQuestions $parked,
        private LatestRoundStatus $rounds,
        private ClockInterface $clock,
        #[Autowire(param: MaintainerServices::URGENT_SHARE)]
        private float $urgentShare,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('The project, as named in the configuration')] string $project): int
    {
        $work = $this->workSource->openWork($project);
        if (!$work instanceof OpenWork) {
            $io->getErrorStyle()->error(sprintf('The open work of project %s could not be read in full, so no report is shown; the log says why.', $this->printable($project)));

            return Command::FAILURE;
        }

        $report = FlowReport::of($work, $this->holdersOf($project, $work), DateTimeImmutable::createFromInterface($this->clock->now()));

        $this->printLine($io, sprintf('Flow report of project %s:', $project));
        $this->printHandOvers($io, $report);
        $this->printOverdueMilestones($io, $report);
        $this->printPriorityMix($io, $report);

        return Command::SUCCESS;
    }

    private function printable(string $line): string
    {
        // Unicode's controls, format characters and line breaks too, the set ShowQueueCommand strips; text that is not UTF-8 keeps only its printable ASCII.
        return preg_replace(self::UNICODE_CONTROLS, ' ', $line) ?? (string) preg_replace('/[^\x20-\x7E]/', '?', $line);
    }

    // A task that waits on both is listed once, on a person, because the people on its pull request act first.
    /**
     * @return array<int, Holder>
     */
    private function holdersOf(string $project, OpenWork $work): array
    {
        $holders = array_fill_keys(array_map(static fn (ParkedTask $task): int => $task->number, $this->parked->tasksOf($project)), Holder::Session);
        foreach ($work->tasks as $task) {
            if ($this->waitsOnAPerson($project, $task)) {
                $holders[$task->number] = Holder::Person;
            }
        }

        return $holders;
    }

    private function waitsOnAPerson(string $project, OpenTask $task): bool
    {
        return array_any($task->changes, fn (TaskChange $change): bool => ReviewStatus::WaitingOnYou === $this->rounds->of($project, $change->address));
    }

    // Raw and without control characters, because a title is issue text anyone can write and must not restyle or rewrite the terminal.
    private function printLine(SymfonyStyle $io, string $line): void
    {
        $io->writeln($this->printable($line), OutputInterface::OUTPUT_RAW);
    }

    private function printHandOvers(SymfonyStyle $io, FlowReport $report): void
    {
        $this->printLine($io, 'Hand-overs by what they hold:');
        if ([] === $report->handOvers) {
            $io->writeln('  no task waits on a session or a person');
        }

        foreach ($report->handOvers as $handOver) {
            $this->printLine($io, sprintf('  %s', $this->handOverLine($handOver)));
        }
    }

    private function handOverLine(HandOver $handOver): string
    {
        $holder = match ($handOver->holder) {
            Holder::Session => 'parked on a question for a session',
            Holder::Person => 'its review waits on you',
        };

        return sprintf('#%d %s: %s, holds %d open tasks', $handOver->task->number, $handOver->task->title, $holder, $handOver->openTasksBehind);
    }

    private function printOverdueMilestones(SymfonyStyle $io, FlowReport $report): void
    {
        $this->printLine($io, 'Overdue milestones with open work:');
        if ([] === $report->overdueMilestones && [] === $report->milestonesToClose) {
            $io->writeln('  none');
        }

        foreach ($report->overdueMilestones as $milestone) {
            $this->printLine($io, sprintf('  %s: %d open tasks', $this->milestoneName($milestone), count($milestone->openTasks)));
        }

        foreach ($report->milestonesToClose as $milestone) {
            $this->printLine($io, sprintf('  %s: no open item, one to close (the owner decides)', $this->milestoneName($milestone)));
        }
    }

    private function milestoneName(Milestone $milestone): string
    {
        return sprintf('%s (#%d, due %s)', $milestone->title, $milestone->number, $milestone->due?->format('Y-m-d') ?? '');
    }

    private function printPriorityMix(SymfonyStyle $io, FlowReport $report): void
    {
        $this->printLine($io, 'Priority mix of the open tasks:');
        if ([] === $report->priorityMix) {
            $io->writeln('  no open task');
        }

        foreach ($report->priorityMix as $share) {
            $this->printLine($io, $this->shareLine($share));
        }

        if ($report->hasTooManyUrgent($this->urgentShare)) {
            $this->printLine($io, sprintf('  finding for the session: more than %s of the open tasks are urgent (maintainer.urgent_share)', $this->threshold($this->urgentShare)));
        }
    }

    private function shareLine(PriorityShare $share): string
    {
        return sprintf('  %s: %d (%s)', $share->priority->value, $share->openTasks, $this->percent($share->share));
    }

    private function percent(float $share): string
    {
        return sprintf('%s%%', round($share * 100, 1));
    }

    // Cut to four decimals and never rounded, because the line says "more than" the setting and any rounding up claims more than the owner set; the point moves in the share's shortest digits as text, because multiplying by 100 or formatting with a fixed precision rounds (0.9999 times 100 is 99.98999...).
    private function threshold(float $share): string
    {
        // The setting is never below zero, so the absolute value only turns negative zero, which the configuration accepts, into zero.
        [$digits, $exponent] = $this->shortestDigits(abs($share));
        $point = $exponent + 3;
        $digits = str_repeat('0', max(0, -$point)).$digits;
        $point = max(0, $point);
        $digits = str_pad($digits, $point + 4, '0');
        $percent = ltrim(substr($digits, 0, $point), '0');
        $kept = rtrim(substr($digits, $point, 4), '0');

        return sprintf('%s%s%%', '' === $percent ? '0' : $percent, '' === $kept ? '' : '.'.$kept);
    }

    // The fewest significant digits that read back as the same float, with the exponent of the first one, found by trying each length, because that reads no PHP setting (`var_export` follows `serialize_precision`); the digits are compared rebuilt with a point, because `%e` writes the locale's decimal separator.
    /**
     * @return array{string, int}
     */
    private function shortestDigits(float $share): array
    {
        $precision = 0;
        do {
            [$mantissa, $exponent] = [...explode('e', sprintf('%.'.$precision.'e', $share), 2), '0'];
            $digits = (string) preg_replace('/\D/', '', $mantissa);
            $same = (float) sprintf('0.%se%d', $digits, (int) $exponent + 1) === $share;
        } while (!$same && ++$precision <= 16);

        return [$digits, (int) $exponent];
    }
}
