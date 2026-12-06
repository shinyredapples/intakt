<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Intakt\Plugin\GitHubForge\Contract\TaskLabels;
use Symfony\Component\Lock\LockFactory;

// The Needs-you item is the first record and every step after it is found again on a retry, so a hand-over interrupted anywhere ends with one item, one label and one comment, and never builds the task again.
final readonly class HandOverTask
{
    public const string LABEL = 'intakt:needs-you';

    public function __construct(
        private Ledger $ledger,
        private TaskLabels $labels,
        private TaskComments $comments,
        private LockFactory $locks,
    ) {
    }

    // Under one lock per task, taken without waiting, because the key's read, the item check and its append, and the comment's read and post must not interleave with a second hand-over of the same task. True when this call finished the hand-over, false when it was already finished.
    /**
     * @throws TaskNotHandedOver
     */
    public function handOver(HandedOverTask $task): bool
    {
        $this->confirmIssueNumber($task);
        $lock = $this->locks->createLock($task->lockName());

        if (!$lock->acquire()) {
            throw TaskNotHandedOver::busy($task->project, $task->task);
        }

        try {
            $newest = $this->newestBuildStepOf($task);
            $handOver = new KeyedHandOver($task, $task->keyAfter($newest));

            // Checked under the lock, because an old stop must not hand a task over that was built on since; only an item the newer build already has is still finished (#1572, D1).
            if ($task->isBuiltOnSince($newest) && !$this->isItemRecorded($handOver)) {
                return false;
            }

            return $this->finished($handOver);
        } finally {
            $lock->release();
        }
    }

    // Before any record, because an item for a number the forge refuses would wait on the owner for good.
    /**
     * @throws TaskNotHandedOver
     */
    private function confirmIssueNumber(HandedOverTask $task): void
    {
        if ($task->task < 1) {
            throw TaskNotHandedOver::notAnIssue($task->project, $task->task);
        }
    }

    // The newest build step row of the task, empty before any, because a hand-over is a new one only after a new build step (#1572, D2).
    private function newestBuildStepOf(HandedOverTask $task): string
    {
        $newest = '';

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $task->task)), LedgerEventKind::BuildStepEnded) as $recorded) {
            if ($task->isBuiltBy(PayloadFields::of($recorded))) {
                $newest = $recorded->id->toRfc4122();
            }
        }

        return $newest;
    }

    private function isItemRecorded(KeyedHandOver $handOver): bool
    {
        return $this->ledger->newestOfKindAbout(LedgerEventKind::TaskHandedOver, $handOver->key) instanceof RecordedEvent;
    }

    /**
     * @throws TaskNotHandedOver
     */
    private function finished(KeyedHandOver $handOver): bool
    {
        if ($this->isCompleted($handOver)) {
            return false;
        }

        $this->itemRecorded($handOver);
        $this->labelled($handOver->task);
        $this->commented($handOver);
        $this->completed($handOver);

        return true;
    }

    private function isCompleted(KeyedHandOver $handOver): bool
    {
        return $this->ledger->newestOfKindAbout(LedgerEventKind::HandOverCompleted, $handOver->key) instanceof RecordedEvent;
    }

    // Not again when a row of the hand-over exists, because a second row would show the owner a second item for one outcome.
    /**
     * @throws TaskNotHandedOver
     */
    private function itemRecorded(KeyedHandOver $handOver): void
    {
        if ($this->isItemRecorded($handOver)) {
            return;
        }

        $task = $handOver->task;
        $this->appended(LedgerEventKind::TaskHandedOver, $handOver, ['cause' => $task->cause->value, 'change' => $task->change, 'head' => $task->head]);
    }

    /**
     * @throws TaskNotHandedOver
     */
    private function labelled(HandedOverTask $task): void
    {
        try {
            $this->labels->add($task->project, $task->task, self::LABEL);
        } catch (ForgeWriteFailed $failure) {
            throw TaskNotHandedOver::notFinished($task->project, $task->task, 'the label was not added: '.$failure->getMessage());
        }
    }

    // Keyed by the hand-over, so a retry after a failed answer posts no second comment.
    /**
     * @throws TaskNotHandedOver
     */
    private function commented(KeyedHandOver $handOver): void
    {
        $task = $handOver->task;
        $comment = new KeyedComment(sprintf('Intakt handed this task over (%s). It needs a person to decide what happens next.', $task->cause->value), $handOver->key);

        try {
            $this->comments->postOnce($task->project, $task->task, $comment);
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited $failure) {
            throw TaskNotHandedOver::notFinished($task->project, $task->task, 'the comment was not posted: '.$failure->getMessage());
        }
    }

    /**
     * @throws TaskNotHandedOver
     */
    private function completed(KeyedHandOver $handOver): void
    {
        $this->appended(LedgerEventKind::HandOverCompleted, $handOver, []);
    }

    /**
     * @param array<string, string> $fields
     *
     * @throws TaskNotHandedOver
     */
    private function appended(LedgerEventKind $kind, KeyedHandOver $handOver, array $fields): void
    {
        $task = $handOver->task;
        $payload = json_encode(['project' => $task->project, 'task' => (string) $task->task, ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent($kind, $payload, $handOver->key));

        if (!$appended->succeeded()) {
            throw TaskNotHandedOver::notRecorded($task->project, $task->task, (string) $appended->failure);
        }
    }
}
