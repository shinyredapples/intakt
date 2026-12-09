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
    private const string FAILURE = '/\b(?:errors?|fail(?:ed|ures?)?|fatal|expected|exception)\b|AssertionError/i';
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

        $lines = $this->linesOfStep($log, $step['start'], $step['end']);

        return new FailedStepExcerpt($step['name'], $this->fromFirstFailure($lines) ?? array_slice(array_column($lines, 'text'), -self::MAX_LINES));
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
            if ('failure' === $this->conclusionOf($step) && (null === $failed || $this->numberOf($step) < $this->numberOf($failed))) {
                $failed = $step;
            }
        }

        return null === $failed ? null : [
            'name' => $this->textOf($failed, 'name'),
            'start' => $this->moment($this->textOf($failed, 'started_at')),
            'end' => $this->moment($this->textOf($failed, 'completed_at')),
        ];
    }

    /**
     * @param array<mixed> $job
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function steps(array $job): array
    {
        $steps = $job['steps'] ?? null;
        if (!is_array($steps) || !array_is_list($steps)) {
            throw new ForgeReadFailed('GitHub answered a job without a list of steps.');
        }

        foreach ($steps as $step) {
            if (!is_array($step) || !is_int($step['number'] ?? null)) {
                throw new ForgeReadFailed('GitHub answered a job step without its number.');
            }
        }

        return $steps;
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
     */
    private function numberOf(array $step): int
    {
        return is_int($step['number']) ? $step['number'] : 0;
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

        $fraction = rtrim($parts[2], '0');

        // Read as a whole second when only zeros, because GitHub writes whole-second step moments as `.000`.
        return new LogMoment($this->moments->parse($parts[1].$parts[3])->getTimestamp(), (int) str_pad($fraction, 9, '0'), '' === $fraction);
    }

    /**
     * @param iterable<string> $log
     *
     * @return list<array{text: string, candidate: bool}>
     *
     * @throws ForgeReadFailed
     */
    private function linesOfStep(iterable $log, LogMoment $start, LogMoment $end): array
    {
        $lines = [];
        $inCommandEcho = false;
        foreach ($this->window($log, $start, $end) as $text) {
            $inCommandEcho = str_starts_with($text, self::COMMAND_ECHO) || ($inCommandEcho && !str_starts_with($text, self::GROUP_END));
            $lines[] = ['text' => $text, 'candidate' => !$inCommandEcho && $this->namesAFailure($text)];
        }

        return $lines;
    }

    /**
     * @param iterable<string> $log
     *
     * @return iterable<string>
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
                yield $text;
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

        return !str_starts_with($text, self::MARKER) && 1 === preg_match(self::FAILURE, $text);
    }

    /**
     * @param list<array{text: string, candidate: bool}> $lines
     *
     * @return list<string>|null
     */
    private function fromFirstFailure(array $lines): ?array
    {
        $first = array_find_key($lines, static fn (array $line): bool => $line['candidate']);

        return null === $first ? null : array_slice(array_column($lines, 'text'), $first, self::MAX_LINES);
    }
}
