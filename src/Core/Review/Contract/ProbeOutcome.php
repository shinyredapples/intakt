<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Closure;

// A failure of the path is an outcome like a run, because a probe step that throws would stop the review it only serves; the output is what bin/probe printed for a run, and the reason otherwise; the seconds are the probe's own run time, which its review's budget is charged.
final readonly class ProbeOutcome
{
    public string $output;

    // Scrubbed here for every state, because a reason can carry bytes that are no UTF-8 (an install's error output, a crash message), and one such byte makes the outcome fail to encode as JSON.
    private function __construct(
        public ProbeState $state,
        public ?int $exitCode,
        string $output,
        public float $seconds,
        // The bytes kept before a cut tail at the output's end; private and never shown, because they are not redacted yet.
        private ?string $beforeTheCut = null,
        private int $tailBytes = 0,
    ) {
        $this->output = mb_scrub($output, 'UTF-8');
    }

    /**
     * @param Closure(string): string $redacted
     */
    public function redactedBy(Closure $redacted): self
    {
        if (null === $this->beforeTheCut) {
            return new self($this->state, $this->exitCode, $redacted($this->output), $this->seconds);
        }

        // With the bytes before the cut, so a credential the cut fell in is found whole; then cut back to the tail's length.
        $tail = $redacted($this->beforeTheCut.substr($this->output, -$this->tailBytes));

        return new self($this->state, $this->exitCode, $redacted(substr($this->output, 0, -$this->tailBytes)).mb_strcut($tail, max(0, strlen($tail) - $this->tailBytes), null, 'UTF-8'), $this->seconds);
    }

    // Only for an output that ends with the marked tail, so a fixed reason never takes the kept bytes.
    public function cutAfter(?string $beforeTheCut, string $markedTail): self
    {
        return null === $beforeTheCut || !str_ends_with($this->output, $markedTail) ? $this : new self($this->state, $this->exitCode, $this->output, $this->seconds, mb_scrub($beforeTheCut, 'UTF-8'), strlen($markedTail) - 3);
    }

    public function printedByTheProbe(): string
    {
        return (string) preg_replace(sprintf('/exit code: %d\n?\z/', (int) $this->exitCode), '', $this->output);
    }

    public static function ran(int $exitCode, string $output, float $seconds): self
    {
        return new self(ProbeState::Ran, $exitCode, $output, $seconds);
    }

    public static function timedOut(string $reason, float $seconds): self
    {
        return new self(ProbeState::TimedOut, null, $reason, $seconds);
    }

    public static function outOfBudget(string $reason): self
    {
        return new self(ProbeState::OutOfBudget, null, $reason, 0.0);
    }

    // With the seconds of a probe bin/probe started but did not end, because the review spent them; the path's own failures cost none.
    public static function pathBroken(string $reason, float $seconds = 0.0): self
    {
        return new self(ProbeState::PathBroken, null, $reason, $seconds);
    }

    public static function mainLockFailed(string $reason): self
    {
        return new self(ProbeState::MainLockFailed, null, $reason, 0.0);
    }

    public static function headLockFailed(string $reason): self
    {
        return new self(ProbeState::HeadLockFailed, null, $reason, 0.0);
    }
}
