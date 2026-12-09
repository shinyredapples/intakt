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

        $ownEcho = $this->ownEcho($steps, $step['number'], $step['start']);

        return new FailedStepExcerpt($step['name'], $this->linesOfStep($log, $step['start'], $step['end'], $ownEcho));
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
     * Only a step before that completed in or after the start second can have printed in it, and each step opens with one echo.
     *
     * @param list<array{number: int, step: array<mixed>}> $steps
     *
     * @throws ForgeReadFailed
     */
    private function ownEcho(array $steps, int $failed, LogMoment $start): ?int
    {
        $overlapping = false;
        $startedInTheSecond = 0;
        foreach ($steps as $step) {
            if ($step['number'] >= $failed) {
                continue;
            }

            $end = $this->optionalMoment($step['step'], 'completed_at');
            $overlapping = $overlapping || ($end instanceof LogMoment && !$end->isBeforeTheSecondOf($start));
            $began = $this->optionalMoment($step['step'], 'started_at');
            $startedInTheSecond += $began instanceof LogMoment && $began->sharesTheWholeSecondOf($start) ? 1 : 0;
        }

        return $overlapping ? $startedInTheSecond + 1 : null;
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
     * @param iterable<string> $log
     *
     * @return list<string>
     *
     * @throws ForgeReadFailed
     */
    private function linesOfStep(iterable $log, LogMoment $start, LogMoment $end, ?int $ownEcho): array
    {
        $selection = new StepLineSelection($start, $ownEcho);
        // Stops right after the line that completes the excerpt, because reading one line more can fail or wait on the forge.
        foreach ($this->window($log, $start, $end) as [$moment, $text]) {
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
