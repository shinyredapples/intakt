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
        $reading = new GateStepReading();
        $moment = null;
        foreach ($log as $line) {
            [$stamp, $text] = $this->stamps->lineOf($line);
            // An unstamped line takes the moment of the last stamped line before it, as CiLogExcerpt bounds a step, because otherwise an earlier step's unstamped summary would escape the start bound.
            $moment = $stamp ?? $moment;
            // Stops at the first line GitHub stamped after the gate step completed, because a later step's error or output is not the check's; the code under test cannot set a line's stamp.
            if ($gateStep->hasEndedBefore($moment)) {
                break;
            }
            $reading = $this->withLine($reading, [$moment, $text], $gateStep);
            // A summary before the gate step's start second is an earlier step's, so it must not hold the gate step's own header off.
            if ($gateStep->hasNotStartedBy($moment)) {
                $reading = $reading->withoutSummaries();
            }
        }

        return null === $reading->vouchedSummary ? [] : $this->failedGatesOf($reading->vouchedSummary);
    }

    // Up to the start's second every step header is read to its `##[endgroup]`, because the gate step's own header may follow an earlier step that mentions `bin/check`. Before the completion second a header inside the gate step is its output, because the code under test can print one of its own.
    /**
     * @param array{?LogMoment, string} $line
     */
    private function withLine(GateStepReading $reading, #[SensitiveParameter] array $line, GateStepWindow $gateStep): GateStepReading
    {
        [$moment, $text] = $line;
        $opensAStep = str_starts_with($text, self::STEP_START);
        $place = $reading->place;

        return match (true) {
            GateStepPlace::PastTheNextStepsHeader === $place => $this->pastTheNextStepsHeader($reading, $text),
            GateStepPlace::InAStepHeader === $place => $this->inAStepHeader($reading, $text),
            GateStepPlace::InAHeaderInTheGateStep === $place => $this->inAHeaderInTheGateStep($reading, $text),
            $opensAStep && GateStepPlace::InTheGateStep === $place && $gateStep->isInTheEndSecond($moment) => $this->headerInTheCompletionSecond($reading, $line, $gateStep),
            $opensAStep && GateStepPlace::InTheGateStep === $place && $gateStep->isNotPastTheStartSecond($moment) => new GateStepReading(GateStepPlace::InAHeaderInTheGateStep, str_contains($text, self::GATE_COMMAND), null, $reading->vouchedSummary),
            $opensAStep && GateStepPlace::OutsideTheGateStep === $place => new GateStepReading(GateStepPlace::InAStepHeader, str_contains($text, self::GATE_COMMAND)),
            GateStepPlace::InTheGateStep === $place => $this->inTheGateStep($reading, $text),
            default => $reading,
        };
    }

    // A runner error after the next step's header is that step's own failure when the header is real, and the gate step's real end after a forged one, so it names no gate.
    private function pastTheNextStepsHeader(GateStepReading $reading, #[SensitiveParameter] string $text): GateStepReading
    {
        return str_starts_with($text, self::RUNNER_ERROR) ? new GateStepReading(GateStepPlace::PastTheNextStepsHeader) : $reading;
    }

    // Classified by the whole group, because the gate step's header can follow an earlier step's vouched summary in one second; no step after `Run the gates` in .github/workflows/ci.yml names `bin/check`.
    private function inAStepHeader(GateStepReading $reading, #[SensitiveParameter] string $text): GateStepReading
    {
        return match (true) {
            // A runner error inside a header ends the step the header sits in, because no real header carries one: after a header the gate step printed, it is the gate step's kill or timeout.
            str_starts_with($text, self::RUNNER_ERROR) => new GateStepReading(GateStepPlace::InAStepHeader, $reading->headerNamesTheCheck),
            self::HEADER_END !== $text => new GateStepReading(GateStepPlace::InAStepHeader, $reading->headerNamesTheCheck || str_contains($text, self::GATE_COMMAND), null, $reading->vouchedSummary),
            $reading->headerNamesTheCheck => new GateStepReading(GateStepPlace::InTheGateStep),
            null !== $reading->vouchedSummary => new GateStepReading(GateStepPlace::PastTheNextStepsHeader, false, null, $reading->vouchedSummary),
            default => new GateStepReading(),
        };
    }

    // Before the completion second no next step can have started, so a header that does not name `bin/check` was printed inside the gate step and the step goes on; one that does is the gate step's own header after an earlier step that mentions it.
    private function inAHeaderInTheGateStep(GateStepReading $reading, #[SensitiveParameter] string $text): GateStepReading
    {
        return match (true) {
            str_starts_with($text, self::RUNNER_ERROR) => new GateStepReading(GateStepPlace::InAHeaderInTheGateStep, $reading->headerNamesTheCheck),
            self::HEADER_END !== $text => new GateStepReading(GateStepPlace::InAHeaderInTheGateStep, $reading->headerNamesTheCheck || str_contains($text, self::GATE_COMMAND), null, $reading->vouchedSummary),
            $reading->headerNamesTheCheck => new GateStepReading(GateStepPlace::InTheGateStep),
            default => new GateStepReading(GateStepPlace::InTheGateStep, false, null, $reading->vouchedSummary),
        };
    }

    // GitHub gives the completion in whole seconds and every step .github/workflows/ci.yml runs after a failed gate step opens with `##[group]Run `. Only the gate step's own header falls in its start second, so a header past it is the next step's at once, and one in it keeps the vouched summary until its `##[endgroup]`.
    /**
     * @param array{?LogMoment, string} $line
     */
    private function headerInTheCompletionSecond(GateStepReading $reading, #[SensitiveParameter] array $line, GateStepWindow $gateStep): GateStepReading
    {
        [$moment, $text] = $line;

        return $gateStep->isNotPastTheStartSecond($moment)
            ? new GateStepReading(GateStepPlace::InAStepHeader, str_contains($text, self::GATE_COMMAND), null, $reading->vouchedSummary)
            : new GateStepReading(GateStepPlace::PastTheNextStepsHeader, false, null, $reading->vouchedSummary);
    }

    // Only the summary right before the step's end, because the change under test can print one and then be killed or run out of time.
    private function inTheGateStep(GateStepReading $reading, #[SensitiveParameter] string $text): GateStepReading
    {
        return match (true) {
            self::CHECK_FAILED === $text => new GateStepReading(GateStepPlace::InTheGateStep, false, null, $reading->pendingSummary),
            str_starts_with($text, self::RUNNER_ERROR) => new GateStepReading(GateStepPlace::InTheGateStep),
            str_starts_with($text, self::RUNNER_LINE) => $reading,
            default => new GateStepReading(GateStepPlace::InTheGateStep, false, str_starts_with($text, self::SUMMARY_START) ? $text : null, $reading->vouchedSummary),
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
