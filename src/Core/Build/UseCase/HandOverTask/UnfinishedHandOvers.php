<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;

// A Needs-you item without its completion row, rebuilt from the item's own fields, because a hand-over that stopped halfway must be finished whatever the pull request's state is now.
final readonly class UnfinishedHandOvers
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    /**
     * @return list<HandedOverTask>
     */
    public function ofPullRequest(string $project, int $number): array
    {
        $unfinished = [];
        $mentions = new Mentions('"project":'.json_encode($project, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

        foreach ($this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::TaskHandedOver) as $recorded) {
            $task = $this->handOverOf($recorded);

            if ($task instanceof HandedOverTask && $project === $task->project && (string) $number === ChangeAddress::pullRequestNumber($task->change) && !$this->isCompleted($task)) {
                $unfinished[$task->key()] = $task;
            }
        }

        return array_values($unfinished);
    }

    // Null for a row that lacks a field, because a hand-over is only finished with the issue, cause, pull request, head and build step its item named; a row written before items named their build step lacks it and is skipped.
    private function handOverOf(RecordedEvent $recorded): ?HandedOverTask
    {
        $payload = PayloadFields::of($recorded);
        $project = $payload->text('project');
        $task = $payload->text('task');
        $cause = OutcomeCause::tryFrom((string) $payload->text('cause'));
        $change = $payload->text('change');
        $head = $payload->text('head');
        $buildStep = $payload->text('build_step');

        if (null === $project || null === $task || !ctype_digit($task) || !$cause instanceof OutcomeCause || null === $change || null === $head || null === $buildStep) {
            return null;
        }

        $handOver = new HandedOverTask($project, (int) $task, $cause, $change, $head, $buildStep);

        // Because a row whose fields do not make its own subject was not written by HandOverTask.
        return $handOver->key() === $recorded->event->subject ? $handOver : null;
    }

    private function isCompleted(HandedOverTask $task): bool
    {
        return $this->ledger->newestOfKindAbout(LedgerEventKind::HandOverCompleted, $task->key()) instanceof RecordedEvent;
    }
}
