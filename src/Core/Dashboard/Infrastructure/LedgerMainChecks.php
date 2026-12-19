<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// From the watcher's `main_check_measured` lines, newest check first by its end, because the lines come in the order the watcher read the runs, not the order they ended.
final readonly class LedgerMainChecks
{
    public const int LAST = 10;

    /**
     * @param iterable<RecordedEvent> $events
     *
     * @return array<string, list<array{run: int, attempt: int, completed_at: string, seconds: int}>>
     */
    public function in(iterable $events): array
    {
        $byProject = [];

        foreach ($events as $recorded) {
            $check = LedgerEventKind::MainCheckMeasured === $recorded->event->kind ? $this->measuredIn(PayloadFields::of($recorded)) : null;

            if (null !== $check) {
                // Keyed by run and attempt, because the watcher's per-project lock lives in the install's lock store, and watchers that do not share one store may each record the same attempt.
                $byProject[$check['project']][$check['run'].':'.$check['attempt']] = $check['measured'];
            }
        }

        return array_map($this->newest(...), $byProject);
    }

    // Only a line with a duration, because an attempt that ran no check job has none to show.
    /**
     * @return ?array{project: string, run: int, attempt: int, measured: array{run: int, attempt: int, completed_at: string, seconds: int}}
     */
    private function measuredIn(PayloadFields $fields): ?array
    {
        $project = $fields->text('project');
        $run = $fields->number('run');
        $attempt = $fields->number('attempt');
        $seconds = $fields->number('seconds');
        $completedAt = $this->momentOf($fields->text('completed_at'));

        if (null === $project || null === $run || $run < 1 || null === $attempt || $attempt < 1 || null === $seconds || $seconds < 0 || !$completedAt instanceof DateTimeImmutable) {
            return null;
        }

        return ['project' => $project, 'run' => $run, 'attempt' => $attempt, 'measured' => ['run' => $run, 'attempt' => $attempt, 'completed_at' => $completedAt->format(DATE_ATOM), 'seconds' => $seconds]];
    }

    // In UTC, so the formatted moments order as the moments do; a parse with warnings is refused, because PHP moves a day the calendar lacks to another day, and a null byte is refused before the parse, which would throw on it.
    private function momentOf(?string $text): ?DateTimeImmutable
    {
        $moment = null === $text || str_contains($text, "\0") ? false : DateTimeImmutable::createFromFormat(DATE_ATOM, $text, new DateTimeZone('UTC'));

        return false === $moment || false !== DateTimeImmutable::getLastErrors() ? null : $moment->setTimezone(new DateTimeZone('UTC'));
    }

    // Ties broken by run and attempt, so two checks that ended in the same second keep one order.
    /**
     * @param array<string, array{run: int, attempt: int, completed_at: string, seconds: int}> $checks
     *
     * @return list<array{run: int, attempt: int, completed_at: string, seconds: int}>
     */
    private function newest(array $checks): array
    {
        usort($checks, static fn (array $one, array $other): int => [$other['completed_at'], $other['run'], $other['attempt']] <=> [$one['completed_at'], $one['run'], $one['attempt']]);

        return array_slice($checks, 0, self::LAST);
    }
}
