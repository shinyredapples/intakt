<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ledger\Contract\PayloadFields;

// One rule for the duration of main's and the pull requests' check lines, so the status reads both the same way.
final readonly class MeasuredCheckFields
{
    // Only a line with a duration, because an attempt that ran no check job has none to show.
    /**
     * @return ?array{run: int, attempt: int, completed_at: string, seconds: int}
     */
    public function of(PayloadFields $fields): ?array
    {
        $run = $fields->number('run');
        $attempt = $fields->number('attempt');
        $seconds = $fields->number('seconds');
        $completedAt = $this->momentOf($fields->text('completed_at'));

        if (null === $run || $run < 1 || null === $attempt || $attempt < 1 || null === $seconds || $seconds < 0 || !$completedAt instanceof DateTimeImmutable) {
            return null;
        }

        return ['run' => $run, 'attempt' => $attempt, 'completed_at' => $completedAt->format(DATE_ATOM), 'seconds' => $seconds];
    }

    // By the check's end, because the lines come in the order the watcher read the runs, not the order they ended; ties broken by run and attempt, so two checks that ended in the same second keep one order.
    /**
     * @param array<array-key, array{run: int, attempt: int, completed_at: string, seconds: int}> $checks
     *
     * @return list<array{run: int, attempt: int, completed_at: string, seconds: int}>
     */
    public function newest(array $checks, int $last): array
    {
        usort($checks, static fn (array $one, array $other): int => [$other['completed_at'], $other['run'], $other['attempt']] <=> [$one['completed_at'], $one['run'], $one['attempt']]);

        return array_slice($checks, 0, $last);
    }

    // In UTC, so the formatted moments order as the moments do; a parse with warnings is refused, because PHP moves a day the calendar lacks to another day, and a null byte is refused before the parse, which would throw on it.
    private function momentOf(?string $text): ?DateTimeImmutable
    {
        $moment = null === $text || str_contains($text, "\0") ? false : DateTimeImmutable::createFromFormat(DATE_ATOM, $text, new DateTimeZone('UTC'));

        return false === $moment || false !== DateTimeImmutable::getLastErrors() ? null : $moment->setTimezone(new DateTimeZone('UTC'));
    }
}
