<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;

// A Needs-you item without its completion row, rebuilt from the item's own fields, because a hand-over that stopped halfway must be finished whatever the pull request's state is now. Only while it is its task's current hand-over, because a build step recorded since it took its item away (#4504, D2).
final readonly class UnfinishedHandOvers
{
    public function __construct(
        private Ledger $ledger,
        private CurrentHandOver $current,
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
            $task = HandedOverTask::recordedIn($recorded);

            if ($task instanceof HandedOverTask && $project === $task->project && (string) $number === ChangeAddress::pullRequestNumber($task->change) && !$this->isCompleted($task) && $this->isCurrent($task)) {
                $unfinished[$task->key()] = $task;
            }
        }

        return array_values($unfinished);
    }

    private function isCompleted(HandedOverTask $task): bool
    {
        return $this->ledger->newestOfKindAbout(LedgerEventKind::HandOverCompleted, $task->key()) instanceof RecordedEvent;
    }

    private function isCurrent(HandedOverTask $task): bool
    {
        return $this->current->of($task->project, $task->task)?->key() === $task->key();
    }
}
