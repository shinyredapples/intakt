<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;

// The id of the task's newest build step row, because a hand-over is keyed on the build that led to it, and rows come back in append order, so the last match is the newest.
final readonly class NewestBuildStep
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    public function of(string $project, int $task): ?string
    {
        $newest = null;

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $task)), LedgerEventKind::BuildStepEnded) as $recorded) {
            $payload = PayloadFields::of($recorded);

            // Checked again on the decoded row, because the text match also finds another project's task of the same number.
            if ($project === $payload->text('project') && (string) $task === $payload->text('task')) {
                $newest = $recorded->id->toRfc4122();
            }
        }

        return $newest;
    }
}
