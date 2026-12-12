<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use SensitiveParameter;
use stdClass;

// Only a summary the runner's own lines vouch for counts, because the change under test writes to the same log (config/gates/src/CheckCommand.php prints it).
final readonly class CheckSummary
{
    private const string STAMP = '/^\x{FEFF}?\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2}) /u';
    private const string STEP_START = '##[group]Run ';
    private const string HEADER_END = '##[endgroup]';
    private const string GATE_COMMAND = 'bin/check';
    private const string RUNNER_LINE = '##[';
    private const string RUNNER_ERROR = '##[error]';
    // Exact, because a kill, a timeout or a cancel after a forged summary ends the step with another line than the exit `bin/check` gives.
    private const string CHECK_FAILED = '##[error]Process completed with exit code 1.';
    private const string SUMMARY_START = '{"result":';
    private const string GATE = '/^[a-z][a-z0-9-]{0,63}\z/';
    private const string PASS = 'pass';
    private const string FAIL = 'fail';
    private const int DEPTH = 3;

    /**
     * @param iterable<string> $log
     *
     * @return list<string>
     *
     * @throws ForgeReadFailed
     */
    public function failedGatesIn(#[SensitiveParameter] iterable $log): array
    {
        // In the step header, in the gate step, the pending summary, the vouched one: a tuple, because the step's lines are read once as they stream in.
        $state = [false, false, null, null];
        foreach ($log as $line) {
            $state = $this->after($state, $this->unstamped($line));
        }

        return null === $state[3] ? [] : $this->failedGatesOf($state[3]);
    }

    private function unstamped(#[SensitiveParameter] string $line): string
    {
        return (string) preg_replace(self::STAMP, '', rtrim($line, "\r\n"));
    }

    /**
     * @param array{bool, bool, ?string, ?string} $state
     *
     * @return array{bool, bool, ?string, ?string}
     */
    private function after(#[SensitiveParameter] array $state, #[SensitiveParameter] string $text): array
    {
        [$inHeader, $inGateStep, $pending, $vouched] = $state;

        // The gate step is never left, because the code under test can print a step header of its own; no later step of the job runs `bin/check`, so the last vouched summary is still the check's.
        return match (true) {
            $inHeader => [self::HEADER_END !== $text, $inGateStep || str_contains($text, self::GATE_COMMAND), $pending, $vouched],
            $inGateStep => [false, true, ...$this->inGateStep($text, $pending, $vouched)],
            str_starts_with($text, self::STEP_START) => [true, false, null, null],
            default => $state,
        };
    }

    // Only the summary right before the step's end, because the change under test can print one and then be killed or run out of time.
    /**
     * @return array{?string, ?string}
     */
    private function inGateStep(#[SensitiveParameter] string $text, #[SensitiveParameter] ?string $pending, #[SensitiveParameter] ?string $vouched): array
    {
        return match (true) {
            self::CHECK_FAILED === $text => [null, $pending],
            str_starts_with($text, self::RUNNER_ERROR) => [null, null],
            str_starts_with($text, self::RUNNER_LINE) => [$pending, $vouched],
            default => [str_starts_with($text, self::SUMMARY_START) ? $text : null, $vouched],
        };
    }

    // Validated without exceptions from PHP's own functions and decoded to objects, because a trace or an associative decode would carry or reshape log text.
    /**
     * @return list<string>
     *
     * @throws ForgeReadFailed
     */
    private function failedGatesOf(#[SensitiveParameter] string $summary): array
    {
        $decoded = json_validate($summary, self::DEPTH) ? json_decode($summary, false, self::DEPTH) : null;
        if (!$decoded instanceof stdClass) {
            throw new ForgeReadFailed('GitHub logged a gate summary that is not JSON.');
        }

        $fields = get_object_vars($decoded);
        $result = $fields['result'] ?? null;
        $failed = $fields['failed'] ?? null;
        if (!is_array($failed) || !array_all($failed, static fn (mixed $gate): bool => is_string($gate) && 1 === preg_match(self::GATE, $gate))) {
            throw new ForgeReadFailed('GitHub logged a gate summary without a list of gate names.');
        }

        $gates = array_values(array_unique(array_filter($failed, is_string(...))));
        // Checked against each other, because `bin/check` never prints a pass that lists a gate or a failure that lists none.
        if ([self::PASS, []] !== [$result, $gates] && (self::FAIL !== $result || [] === $gates)) {
            throw new ForgeReadFailed('GitHub logged a gate summary whose result does not match its failed gates.');
        }

        return $gates;
    }
}
