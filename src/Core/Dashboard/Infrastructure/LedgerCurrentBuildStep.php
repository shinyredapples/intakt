<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ledger\Contract\CurrentBuildStepRule;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

// The row the ledger keeps for the board is the one LedgerBuildSteps::in() reports for the task, because the board's build state is that step alone.
#[AsAlias(CurrentBuildStepRule::class)]
final readonly class LedgerCurrentBuildStep implements CurrentBuildStepRule
{
    public function __construct(private LedgerBuildSteps $steps = new LedgerBuildSteps())
    {
    }

    public function currentOf(RecordedEvents $rowsOfTheTask, string $project, string $task): ?RecordedEvent
    {
        $current = array_last($this->steps->latestRunOf($rowsOfTheTask, $project, $task));

        if (null === $current) {
            return null;
        }

        $found = null;

        foreach ($rowsOfTheTask as $recorded) {
            // The last row that equals the shown step, because the board orders its tasks by that row.
            if (LedgerEventKind::BuildStepEnded === $recorded->event->kind && $current === $this->steps->stepOf($recorded)) {
                $found = $recorded;
            }
        }

        return $found;
    }
}
