<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;

// The first hand-over of a task since its newest build step, whatever head, pull request or key it names, because a task is handed over again only after Intakt recorded a new build step for it (#4504, D2); read in append order, so a build step clears the one before it.
final readonly class CurrentHandOver
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    public function of(string $project, int $task): ?HandedOverTask
    {
        $current = null;

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $task)), LedgerEventKind::TaskHandedOver, LedgerEventKind::BuildStepEnded) as $recorded) {
            $payload = PayloadFields::of($recorded);

            // Checked again on the decoded row, because the text match also finds another project's task of the same number.
            if ($project !== $payload->text('project') || (string) $task !== $payload->text('task')) {
                continue;
            }

            $current = LedgerEventKind::BuildStepEnded === $recorded->event->kind ? null : $current ?? HandedOverTask::recordedIn($recorded);
        }

        return $current;
    }
}
