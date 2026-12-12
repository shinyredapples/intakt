<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use SensitiveParameter;
use stdClass;

// Only a summary the runner's own lines vouch for counts, because the change under test writes to the same log (config/gates/src/CheckCommand.php prints it).
final readonly class CheckSummary
{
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

    public function __construct(private LogStamps $stamps)
    {
    }

    /**
     * @param iterable<string> $log
     *
     * @return list<string>
     *
     * @throws ForgeReadFailed
     */
    public function failedGatesIn(#[SensitiveParameter] iterable $log, GateStepWindow $gateStep): array
    {
        // In the step header, in the gate step, the pending summary, the vouched one, past the next step's header: a tuple, because the step's lines are read once as they stream in.
        $state = [false, false, null, null, false];
        foreach ($log as $line) {
            $stamped = $this->stamps->lineOf($line);
            // Stops at the first line GitHub stamped after the gate step completed, because a later step's error or output is not the check's; the code under test cannot set a line's stamp.
            if ($gateStep->hasEndedBefore($stamped[0])) {
                break;
            }
            $state = $this->withLine($state, $stamped, $gateStep);
            // A summary stamped before the gate step's start second is an earlier step's, so it must not hold the gate step's own header off.
            if ($gateStep->hasNotStartedBy($stamped[0])) {
                $state = [$state[0], $state[1], null, null, $state[4]];
            }
        }

        return null === $state[3] ? [] : $this->failedGatesOf($state[3]);
    }

    // Up to the start's second every step header opens a step, because the gate step's own header may follow an earlier step that mentions `bin/check`; only a header after a vouched summary in the completion's second ends the gate step instead.
    /**
     * @param array{bool, bool, ?string, ?string, bool} $state
     * @param array{?LogMoment, string}                 $stamped
     *
     * @return array{bool, bool, ?string, ?string, bool}
     */
    private function withLine(#[SensitiveParameter] array $state, #[SensitiveParameter] array $stamped, GateStepWindow $gateStep): array
    {
        [$moment, $text] = $stamped;
        $inTheEndSecond = $gateStep->isInTheEndSecond($moment);
        $opensAStep = str_starts_with($text, self::STEP_START);

        return match (true) {
            $state[4] => $this->pastTheNextStepsHeader($state, $text),
            $opensAStep && $gateStep->isNotPastTheStartSecond($moment) && (!$inTheEndSecond || null === $state[3]) => [true, false, null, null, false],
            $inTheEndSecond && $this->opensTheNextStep($state, $text) => [false, false, null, $state[3], true],
            default => $this->after($state, $text),
        };
    }

    // A runner error after the next step's header is that step's own failure when the header is real, and the gate step's real end after a forged one, so it names no gate.
    /**
     * @param array{bool, bool, ?string, ?string, bool} $state
     *
     * @return array{bool, bool, ?string, ?string, bool}
     */
    private function pastTheNextStepsHeader(#[SensitiveParameter] array $state, #[SensitiveParameter] string $text): array
    {
        return str_starts_with($text, self::RUNNER_ERROR) ? [false, false, null, null, true] : $state;
    }

    // Asked only in the completion's second, because GitHub gives it in whole seconds and every step .github/workflows/ci.yml runs after a failed gate step opens with `##[group]Run `.
    /**
     * @param array{bool, bool, ?string, ?string, bool} $state
     */
    private function opensTheNextStep(#[SensitiveParameter] array $state, #[SensitiveParameter] string $text): bool
    {
        return $state[1] && !$state[0] && str_starts_with($text, self::STEP_START);
    }

    /**
     * @param array{bool, bool, ?string, ?string, bool} $state
     *
     * @return array{bool, bool, ?string, ?string, bool}
     */
    private function after(#[SensitiveParameter] array $state, #[SensitiveParameter] string $text): array
    {
        [$inHeader, $inGateStep, $pending, $vouched] = $state;

        // Before the completion second a step header never ends the gate step, because the code under test can print one of its own.
        return match (true) {
            $inHeader => [self::HEADER_END !== $text, $inGateStep || str_contains($text, self::GATE_COMMAND), $pending, $vouched, false],
            $inGateStep => [false, true, ...$this->inGateStep($text, $pending, $vouched), false],
            str_starts_with($text, self::STEP_START) => [true, false, null, null, false],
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
