<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Closure;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;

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
        if ($this->cutInsideAKey()) {
            return $this->withheld();
        }
        $output = null === $this->beforeTheCut ? $redacted($this->output) : $redacted(substr($this->output, 0, -$this->tailBytes)).$this->redactedTail($redacted);

        return new self($this->state, $this->exitCode, $output, $this->seconds);
    }

    // A cut output is withheld because a held value longer than the bytes kept before the cut, or spelled with any number of backslashes, could lie across it unfound.
    /**
     * @param Closure(string): string $redacted
     */
    public function redactedWith(Closure $redacted, Redactor ...$redactors): self
    {
        return null !== $this->beforeTheCut && !array_all($redactors, static fn (Redactor $redactor): bool => $redactor->spellsEachHeldValueWithin(Redaction::LONGEST_HELD)) ? $this->withheld() : $this->redactedBy($redacted);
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

    // A key cut before its begin line is no shape Redaction finds, so an end line with no begin line before it, also in the bytes kept before the cut, withholds the output, as does a failed match.
    private function cutInsideAKey(): bool
    {
        return null !== $this->beforeTheCut && 0 !== preg_match('~\A(?:[^-]++|(?!'.Redaction::PRIVATE_KEY_BEGIN.'|'.Redaction::PRIVATE_KEY_END.')-)*+'.Redaction::PRIVATE_KEY_END.'~', $this->beforeTheCut.substr($this->output, -$this->tailBytes));
    }

    private function withheld(): self
    {
        return new self($this->state, $this->exitCode, Redaction::MARKER.' The output was cut where a credential could lie across the cut unfound, so it is withheld.', $this->seconds);
    }

    // The tail redacted alone, so no byte kept before the cut is shown; when the redaction of those bytes with the tail finds a secret across the cut, only what follows that secret's marker. No marker between the two, because one would split the secret it has to find.
    /**
     * @param Closure(string): string $redacted
     */
    private function redactedTail(Closure $redacted): string
    {
        $alone = $redacted(substr($this->output, -$this->tailBytes));
        $joined = $redacted($this->beforeTheCut.substr($this->output, -$this->tailBytes));

        if (str_ends_with($joined, $alone)) {
            return $alone;
        }

        $same = 0;
        while ($same < min(strlen($joined), strlen($alone)) && $joined[-1 - $same] === $alone[-1 - $same]) {
            ++$same;
        }
        $marker = strpos($joined, Redaction::MARKER, max(0, strlen($joined) - $same - strlen(Redaction::MARKER)));

        return Redaction::MARKER.(false === $marker ? '' : substr($joined, $marker + strlen(Redaction::MARKER)));
    }
}
