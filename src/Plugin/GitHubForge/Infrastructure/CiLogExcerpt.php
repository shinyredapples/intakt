<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\FailedStepExcerpt;

final readonly class CiLogExcerpt
{
    private const string MOMENT = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})$/';
    // GitHub writes whole-second step moments with this fraction, so it says no more than a moment without one.
    private const string WHOLE_SECOND_FRACTION = '000';
    private const string BOM = "\u{FEFF}";
    private const string ZERO_OFFSET = '/^[+-]00:00$/';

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
        $steps = $this->steps($job);
        $step = $this->firstFailedStep($steps);
        if (null === $step) {
            return null;
        }

        if ($step['start']->isPast($step['end'])) {
            throw new ForgeReadFailed('GitHub answered a failed job step that completed before it started.');
        }

        [$startSecond, $earlierEnd] = $this->startSecondOf($steps, $step['number'], $step['start']);

        return new FailedStepExcerpt($step['name'], $this->linesOfStep($log, $step, $startSecond, $earlierEnd));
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
     * @param list<array{number: int, step: array<mixed>}> $steps
     *
     * @return array{number: int, name: string, start: LogMoment, end: LogMoment}|null
     *
     * @throws ForgeReadFailed
     */
    private function firstFailedStep(array $steps): ?array
    {
        $failed = null;
        foreach ($steps as $step) {
            if ('failure' === $this->conclusionOf($step['step']) && (null === $failed || $step['number'] < $failed['number'])) {
                $failed = $step;
            }
        }

        return null === $failed ? null : [
            'number' => $failed['number'],
            'name' => $this->textOf($failed['step'], 'name'),
            'start' => $this->moment($this->textOf($failed['step'], 'started_at')),
            'end' => $this->moment($this->textOf($failed['step'], 'completed_at')),
        ];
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
        // Written as `Z` before parsing, because the parser reads only a moment that formats back to its text and formats a zero offset as `Z`.
        $offset = (string) preg_replace(self::ZERO_OFFSET, 'Z', $parts[3]);

        return new LogMoment(
            $this->moments->parse($parts[1].$offset)->getTimestamp(),
            (int) str_pad($fraction, 9, '0'),
            '' === $fraction || self::WHOLE_SECOND_FRACTION === $fraction,
        );
    }

    /**
     * @param list<array{number: int, step: array<mixed>}> $steps
     *
     * @return array{StartSecond, ?LogMoment}
     *
     * @throws ForgeReadFailed
     */
    private function startSecondOf(array $steps, int $failed, LogMoment $start): array
    {
        // Looks only at steps before, because only a step that completed in or after the start second can have printed there.
        $earlier = array_filter($steps, static fn (array $step): bool => $step['number'] < $failed);
        $shared = false;
        $earlierEnd = null;
        // Reads both moments of every earlier step, skipped ones too, because a moment GitHub would not send is an answer this forge cannot read.
        foreach ($earlier as $step) {
            $this->optionalMoment($step['step'], 'started_at');
            $completed = $this->optionalMoment($step['step'], 'completed_at');
            if (!$completed instanceof LogMoment || $this->wasSkipped($step['step'])) {
                continue;
            }

            $shared = $shared || !$completed->isBeforeTheSecondOf($start);
            // Kept as a lower bound, because a completion given to the fraction shows where that step's output ended, echo or not.
            $earlierEnd = $completed->isExact() && (!$earlierEnd instanceof LogMoment || $earlierEnd->isBefore($completed)) ? $completed : $earlierEnd;
        }

        return [$shared ? StartSecond::Shared : StartSecond::Own, $earlierEnd];
    }

    /**
     * @param array<mixed> $step
     *
     * @throws ForgeReadFailed
     */
    private function optionalMoment(array $step, string $key): ?LogMoment
    {
        $text = $step[$key] ?? null;
        if (null === $text) {
            return null;
        }

        return is_string($text) ? $this->moment($text) : throw new ForgeReadFailed(sprintf('GitHub answered a job step with a %s that is no text.', $key));
    }

    // Left out, because GitHub gives a skipped step moments but prints no echo and no output for it.
    /**
     * @param array<mixed> $step
     *
     * @throws ForgeReadFailed
     */
    private function wasSkipped(array $step): bool
    {
        return 'skipped' === $this->conclusionOf($step);
    }

    /**
     * @param iterable<string>                                           $log
     * @param array{name: string, start: LogMoment, end: LogMoment, ...} $step
     *
     * @return list<string>
     *
     * @throws ForgeReadFailed
     */
    private function linesOfStep(iterable $log, array $step, StartSecond $startSecond, ?LogMoment $earlierEnd): array
    {
        $selection = new StepLineSelection($step['start'], $startSecond);
        // Stops right after the line that completes the excerpt, because reading one line more can fail or wait on the forge.
        foreach ($this->window($log, $step['start'], $step['end']) as [$moment, $text]) {
            if ($earlierEnd instanceof LogMoment && !$earlierEnd->isBefore($moment)) {
                continue;
            }

            $selection->take($moment, $text);
            if ($selection->isComplete()) {
                break;
            }
        }

        return $selection->lines();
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
}
