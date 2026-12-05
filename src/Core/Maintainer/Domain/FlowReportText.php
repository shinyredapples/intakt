<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

use Intakt\Core\Maintainer\Contract\HandOver;
use Intakt\Core\Maintainer\Contract\Holder;
use Intakt\Core\Maintainer\Contract\PriorityShare;
use Intakt\Plugin\WorkSource\Contract\Milestone;

// The report as plain lines, in one place, because the console prints the same text the weekly review session reads.
final readonly class FlowReportText
{
    private const string UNICODE_CONTROLS = '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u';

    /**
     * @return list<string>
     */
    public function lines(string $project, FlowReport $report, float $urgentShare): array
    {
        return [
            sprintf('Flow report of project %s:', $project),
            ...$this->handOvers($report),
            ...$this->overdueMilestones($report),
            ...$this->priorityMix($report, $urgentShare),
        ];
    }

    /**
     * @return list<string>
     */
    private function handOvers(FlowReport $report): array
    {
        if ([] === $report->handOvers) {
            return ['Hand-overs by what they hold:', '  no task waits on a session or a person'];
        }

        return ['Hand-overs by what they hold:', ...array_map(fn (HandOver $handOver): string => sprintf('  %s', $this->handOverLine($handOver)), $report->handOvers)];
    }

    private function handOverLine(HandOver $handOver): string
    {
        $holder = match ($handOver->holder) {
            Holder::Session => 'parked on a question for a session',
            Holder::Person => 'its review waits on you',
        };

        return sprintf('#%d %s: %s, holds %d open tasks', $handOver->task->number, $this->title($handOver->task->title), $holder, $handOver->openTasksBehind);
    }

    // On one line, because a title is issue text anyone can write and a line break in it would start a line of its own in the report, such as a forged "finding for the session"; text that is not UTF-8 keeps only its printable ASCII.
    private function title(string $title): string
    {
        return preg_replace(self::UNICODE_CONTROLS, ' ', $title) ?? (string) preg_replace('/[^\x20-\x7E]/', '?', $title);
    }

    /**
     * @return list<string>
     */
    private function overdueMilestones(FlowReport $report): array
    {
        if ([] === $report->overdueMilestones && [] === $report->milestonesToClose) {
            return ['Overdue milestones with open work:', '  none'];
        }

        return [
            'Overdue milestones with open work:',
            ...array_map(fn (Milestone $milestone): string => sprintf('  %s: %d open tasks', $this->milestoneName($milestone), count($milestone->openTasks)), $report->overdueMilestones),
            ...array_map(fn (Milestone $milestone): string => sprintf('  %s: no open item, one to close (the owner decides)', $this->milestoneName($milestone)), $report->milestonesToClose),
        ];
    }

    private function milestoneName(Milestone $milestone): string
    {
        return sprintf('%s (#%d, due %s)', $this->title($milestone->title), $milestone->number, $milestone->due?->format('Y-m-d') ?? '');
    }

    /**
     * @return list<string>
     */
    private function priorityMix(FlowReport $report, float $urgentShare): array
    {
        if ([] === $report->priorityMix) {
            return ['Priority mix of the open tasks:', '  no open task'];
        }

        $lines = ['Priority mix of the open tasks:', ...array_map($this->shareLine(...), $report->priorityMix)];
        if ($report->hasTooManyUrgent($urgentShare)) {
            $lines[] = sprintf('  finding for the session: more than %s of the open tasks are urgent (maintainer.urgent_share)', $this->threshold($urgentShare));
        }

        return $lines;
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
