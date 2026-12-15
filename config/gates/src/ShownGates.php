<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because a build job's session carries every tool result into each later turn, its builder sees only the gates that failed; the verdict, the report and the raw result still hold every gate.
enum ShownGates
{
    case Every;
    case FailingOnly;

    public const string VARIABLE = 'INTAKT_CHECK_FAILURES_ONLY';

    /**
     * @param array<string, string> $environment
     */
    public static function chosenIn(array $environment): self
    {
        return '1' === ($environment[self::VARIABLE] ?? null) ? self::FailingOnly : self::Every;
    }

    public function shows(GateReport $report): bool
    {
        return self::Every === $this || !$report->isPassing();
    }
}
