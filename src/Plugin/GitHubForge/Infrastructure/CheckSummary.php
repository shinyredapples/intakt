<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use SensitiveParameter;
use stdClass;

// Reads the summary line `bin/check` prints last (config/gates/src/CheckCommand.php), because a red job or step alone names no gate and several gates run in one step.
// The log is untrusted text the change under test can write to, so a summary counts only where the runner's own lines vouch for it.
final readonly class CheckSummary
{
    private const string STAMP = '/^\x{FEFF}?\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2}) /u';
    private const string STEP_START = '##[group]Run ';
    private const string HEADER_END = '##[endgroup]';
    private const string GATE_COMMAND = 'bin/check';
    private const string RUNNER_LINE = '##[';
    private const string RUNNER_ERROR = '##[error]';
    // `bin/check` exits with 1 after it printed its summary; a kill, a timeout or a cancel ends the step with another line.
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
        $inHeader = false;
        $inGateStep = false;
        $pending = null;
        $vouched = null;
        foreach ($log as $line) {
            $text = $this->unstamped($line);
            if (str_starts_with($text, self::STEP_START)) {
                [$inHeader, $inGateStep, $pending] = [true, false, null];
            } elseif ($inHeader) {
                $inHeader = self::HEADER_END !== $text;
                $inGateStep = $inGateStep || str_contains($text, self::GATE_COMMAND);
            } elseif (!$inGateStep) {
                continue;
            } elseif (self::CHECK_FAILED === $text) {
                // Only the summary right before the step's end, because the change under test can print one and then be killed or run out of time.
                [$vouched, $pending] = [$pending, null];
            } elseif (str_starts_with($text, self::RUNNER_ERROR)) {
                [$vouched, $pending] = [null, null];
            } elseif (!str_starts_with($text, self::RUNNER_LINE)) {
                $pending = str_starts_with($text, self::SUMMARY_START) ? $text : null;
            }
        }

        return null === $vouched ? [] : $this->failedGatesOf($vouched);
    }

    private function unstamped(#[SensitiveParameter] string $line): string
    {
        return (string) preg_replace(self::STAMP, '', rtrim($line, "\r\n"));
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

        /** @var list<string> $failed */
        // Checked against each other, because `bin/check` never prints a pass that lists a gate or a failure that lists none.
        if ([self::PASS, []] !== [$result, $failed] && (self::FAIL !== $result || [] === $failed)) {
            throw new ForgeReadFailed('GitHub logged a gate summary whose result does not match its failed gates.');
        }

        return array_values(array_unique($failed));
    }
}
