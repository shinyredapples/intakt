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

    // Read back from the newest entry (each a kind, call, result or error, and a fingerprint), because a step is a call and the result right after it and anything else breaks the run: only the steps after the last break count, and a call still waiting for its result means the session moved on, so a misread report can only make a session look less stuck.
    /**
     * @param list<array{string, string}> $entries
     */
    #[NoDiscard]
    public static function paired(array $entries): self
    {
        $steps = [];
        for ($at = count($entries) - 1; $at > 0 && count($steps) < self::LONGEST && self::pairs($entries[$at - 1], $entries[$at]); $at -= 2) {
            array_unshift($steps, new ToolStep($entries[$at - 1][1], $entries[$at][1], 'error' === $entries[$at][0]));
        }

        return new self($steps);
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

    /**
     * @param array{string, string} $call
     * @param array{string, string} $result
     */
    private static function pairs(array $call, array $result): bool
    {
        return 'call' === $call[0] && 'call' !== $result[0];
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

        return array_all($last, fn ($step, $at) => $step->sameAs($last[$at % 2]));
    }
}
