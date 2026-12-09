<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\FailedStepExcerpt;

final readonly class CiLogExcerpt
{
    // Enough for the line that names a failure and the trace under it, because the cap on characters comes with delivery.
    private const int MAX_LINES = 20;
    private const string MOMENT = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})$/';
    // GitHub writes whole-second step moments with this fraction, so it says no more than a moment without one.
    private const string WHOLE_SECOND_FRACTION = '000';
    private const string FAILURE = '/\b(?:errors?|fail(?:ed|ures?)?|fatal|expected|exception)\b|AssertionError/i';
    // A count of none, as in `0 errors` or `Failures: 0`, reports that nothing failed.
    private const string NONE_COUNTED = '/\b(?:0|no)\s+(?:errors?|fail(?:ed|ures?)|exceptions?)\b|\b(?:errors?|failures?|exceptions?)\s*[:=]\s*0(?!\.?\d)/i';
    private const string MARKER = '##[';
    private const string ERROR_MARKER = '##[error]';
    private const string COMMAND_ECHO = '##[group]Run ';
    private const string GROUP_END = '##[endgroup]';
    private const string BOM = "\u{FEFF}";

    public function __construct(private GitHubMoments $moments)
    {
    }

    /**
     * @param array<mixed>     $job
     * @param iterable<string> $log
     *
     * @throws ForgeReadFailed
     */
    public function of(array $job, iterable $log): ?FailedStepExcerpt
    {
        $step = $this->firstFailedStep($job);
        if (null === $step) {
            return null;
        }

        if ($step['start']->isPast($step['end'])) {
            throw new ForgeReadFailed('GitHub answered a failed job step that completed before it started.');
        }

        return new FailedStepExcerpt($step['name'], $this->linesOfStep($log, $step['start'], $step['end']));
    }

    /**
     * @param array<mixed> $job
     *
     * @return array{name: string, start: LogMoment, end: LogMoment}|null
     *
     * @throws ForgeReadFailed
     */
    private function firstFailedStep(array $job): ?array
    {
        $failed = null;
        foreach ($this->steps($job) as $step) {
            if ('failure' === $this->conclusionOf($step['step']) && (null === $failed || $step['number'] < $failed['number'])) {
                $failed = $step;
            }
        }

        return null === $failed ? null : [
            'name' => $this->textOf($failed['step'], 'name'),
            'start' => $this->moment($this->textOf($failed['step'], 'started_at')),
            'end' => $this->moment($this->textOf($failed['step'], 'completed_at')),
        ];
    }

    /**
     * @param array<mixed> $job
     *
     * @return list<array{number: int, step: array<mixed>}>
     *
     * @throws ForgeReadFailed
     */
    private function steps(array $job): array
    {
        $steps = $job['steps'] ?? null;
        if (!is_array($steps) || !array_is_list($steps)) {
            throw new ForgeReadFailed('GitHub answered a job without a list of steps.');
        }

        return array_map(static fn (mixed $step): array => is_array($step) && is_int($step['number'] ?? null)
            ? ['number' => $step['number'], 'step' => $step]
            : throw new ForgeReadFailed('GitHub answered a job step without its number.'), $steps);
    }

    /**
     * @param array<mixed> $step
     *
     * @throws ForgeReadFailed
     */
    private function conclusionOf(array $step): ?string
    {
        $conclusion = $step['conclusion'] ?? null;

        return null === $conclusion || is_string($conclusion) ? $conclusion : throw new ForgeReadFailed('GitHub answered a job step with a conclusion that is no text.');
    }

    /**
     * @param array<mixed> $step
     *
     * @throws ForgeReadFailed
     */
    private function textOf(array $step, string $key): string
    {
        $text = $step[$key] ?? null;

        return is_string($text) ? $text : throw new ForgeReadFailed(sprintf('GitHub answered a failed job step without its %s.', $key));
    }

    /**
     * @throws ForgeReadFailed
     */
    private function moment(string $text): LogMoment
    {
        if (1 !== preg_match(self::MOMENT, $text, $parts)) {
            throw new ForgeReadFailed('GitHub answered a moment this forge cannot read.');
        }

        $fraction = $parts[2];

        return new LogMoment(
            $this->moments->parse($parts[1].$parts[3])->getTimestamp(),
            (int) str_pad($fraction, 9, '0'),
            '' === $fraction || self::WHOLE_SECOND_FRACTION === $fraction,
        );
    }

    /**
     * Keeps at most twice the excerpt's lines, because a step's log can be far longer than its excerpt.
     *
     * @param iterable<string> $log
     *
     * @return list<string>
     *
     * @throws ForgeReadFailed
     */
    private function linesOfStep(iterable $log, LogMoment $start, LogMoment $end): array
    {
        $last = [];
        $excerpt = null;
        $inCommandEcho = false;
        foreach ($this->window($log, $start, $end) as [$moment, $text]) {
            $mayBeTheStepBefore = $moment->sharesTheWholeSecondOf($start);
            if (null !== $excerpt && self::MAX_LINES === count($excerpt) && !$mayBeTheStepBefore) {
                return $excerpt;
            }

            $inCommandEcho = str_starts_with($text, self::COMMAND_ECHO) || ($inCommandEcho && !str_starts_with($text, self::GROUP_END));
            // The step's own command echo in its first second shows that every line before it there was the step before's.
            if ($mayBeTheStepBefore && str_starts_with($text, self::COMMAND_ECHO)) {
                [$last, $excerpt] = [[], null];
            }

            $last = array_slice([...$last, $text], -self::MAX_LINES);
            if (null === $excerpt && !$inCommandEcho && $this->namesAFailure($text)) {
                $excerpt = [];
            }

            if (null !== $excerpt && count($excerpt) < self::MAX_LINES) {
                $excerpt[] = $text;
            }
        }

        return $excerpt ?? $last;
    }

    /**
     * @param iterable<string> $log
     *
     * @return iterable<array{LogMoment, string}>
     *
     * @throws ForgeReadFailed
     */
    private function window(iterable $log, LogMoment $start, LogMoment $end): iterable
    {
        $moment = null;
        foreach ($log as $raw) {
            [$moment, $text] = $this->stamped($this->clean($raw), $moment);
            if (true === $moment?->isPast($end)) {
                return;
            }

            if (null !== $moment && !$moment->isBefore($start)) {
                yield [$moment, $text];
            }
        }
    }

    // GitHub opens a job's log with a byte order mark, which would hide the stamp of its first line.
    private function clean(string $raw): string
    {
        $line = rtrim($raw, "\r\n");

        return str_starts_with($line, self::BOM) ? substr($line, strlen(self::BOM)) : $line;
    }

    /**
     * @return array{?LogMoment, string}
     *
     * @throws ForgeReadFailed
     */
    private function stamped(string $line, ?LogMoment $previous): array
    {
        [$stamp, $text] = explode(' ', $line, 2) + [1 => ''];

        // GitHub stamps every line it writes, so a line without a stamp continues the output of the line before.
        return 1 === preg_match(self::MOMENT, $stamp) ? [$this->moment($stamp), $text] : [$previous, $line];
    }

    private function namesAFailure(string $text): bool
    {
        if (str_starts_with($text, self::ERROR_MARKER)) {
            return true;
        }

        return !str_starts_with($text, self::MARKER) && 1 === preg_match(self::FAILURE, (string) preg_replace(self::NONE_COUNTED, '', $text));
    }
}
