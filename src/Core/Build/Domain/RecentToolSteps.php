<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Kept apart from the idle limit, because a session stuck in a pattern of tool steps shows it before its idle time is over.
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

    // The same error checked first, because it is the shortest run; it compares the results only, because a session that tries other commands and fails the same way each time is stuck as well.
    #[NoDiscard]
    public function stuckPattern(): ?BuildStopCause
    {
        return match (true) {
            $this->repeatsAnError() => BuildStopCause::RepeatedError,
            $this->repeatsAStep() => BuildStopCause::RepeatedCommand,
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

    private function repeatsAnError(): bool
    {
        $last = array_slice($this->steps, -self::SAME_ERROR);

        return self::SAME_ERROR === count($last) && array_all($last, static fn (ToolStep $step): bool => $step->failed && $step->result === $last[0]->result);
    }

    private function repeatsAStep(): bool
    {
        $last = array_slice($this->steps, -self::SAME_RESULT);

        return self::SAME_RESULT === count($last) && array_all($last, static fn (ToolStep $step): bool => $step->sameAs($last[0]));
    }

    // The two calls must differ, because one command whose output flips between two values is one action, not two alternating.
    private function alternates(): bool
    {
        $last = array_slice($this->steps, -self::ALTERNATING);
        if (count($last) < self::ALTERNATING || $last[0]->call === $last[1]->call) {
            return false;
        }

        return array_all($last, static fn (ToolStep $step, int $at): bool => $step->sameAs($last[$at % 2]));
    }
}
