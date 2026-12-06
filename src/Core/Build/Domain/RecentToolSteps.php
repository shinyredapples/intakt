<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The session's last tool steps, in which a stuck session shows before its idle time is over; the counts are those of OpenHands' stuck detector (https://docs.openhands.dev/sdk/guides/agent-stuck-detector).
#[Exclude]
final readonly class RecentToolSteps
{
    public const int LONGEST = self::ALTERNATING;

    private const int SAME_ERROR = 3;

    private const int SAME_RESULT = 4;

    private const int ALTERNATING = 6;

    /**
     * @param list<ToolStep> $steps
     */
    public function __construct(public array $steps = [])
    {
    }

    // A step is a call and the result right after it; anything else breaks the run, so only the steps after the last break count, and a call still waiting for its result means the session moved on: a misread report can only make a session look less stuck.
    /**
     * @param list<array{string, string}> $entries each a kind (call, result or error) and a fingerprint
     */
    #[NoDiscard]
    public static function paired(array $entries): self
    {
        $steps = [];
        $call = null;
        foreach ($entries as [$kind, $fingerprint]) {
            if ('call' === $kind) {
                $steps = null === $call ? $steps : [];
                $call = $fingerprint;

                continue;
            }

            $steps = null === $call ? [] : [...$steps, new ToolStep($call, $fingerprint, 'error' === $kind)];
            $call = null;
        }

        return new self(null === $call ? array_slice($steps, -self::LONGEST) : []);
    }

    // The same failure checked first, because it is the shortest run and a run of the same error is also a run of the same result.
    #[NoDiscard]
    public function stuckPattern(): ?BuildStopCause
    {
        return match (true) {
            true === $this->repeated(self::SAME_ERROR)?->failed => BuildStopCause::RepeatedError,
            $this->repeated(self::SAME_RESULT) instanceof ToolStep => BuildStopCause::RepeatedCommand,
            $this->alternates() => BuildStopCause::AlternatingActions,
            default => null,
        };
    }

    private function repeated(int $times): ?ToolStep
    {
        $last = array_slice($this->steps, -$times);
        if (count($last) < $times) {
            return null;
        }

        foreach ($last as $step) {
            if (!$step->sameAs($last[0])) {
                return null;
            }
        }

        return $last[0];
    }

    private function alternates(): bool
    {
        $last = array_slice($this->steps, -self::ALTERNATING);
        if (count($last) < self::ALTERNATING || $last[0]->sameAs($last[1])) {
            return false;
        }

        foreach ($last as $at => $step) {
            if (!$step->sameAs($last[$at % 2])) {
                return false;
            }
        }

        return true;
    }
}
