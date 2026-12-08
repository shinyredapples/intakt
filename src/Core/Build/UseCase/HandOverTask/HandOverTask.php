<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Intakt\Plugin\GitHubForge\Contract\TaskLabels;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Contract\Notices;
use Symfony\Component\Lock\LockFactory;

// The Needs-you item is the first record and every step after it is found again on a retry, so a hand-over interrupted anywhere ends with one item, one label, one comment and at most one confirmed push, and never builds the task again.
final readonly class HandOverTask
{
    public const string LABEL = 'intakt:needs-you';

    public function __construct(
        private Ledger $ledger,
        private TaskLabels $labels,
        private TaskComments $comments,
        private LockFactory $locks,
        private ConfiguredRepositories $repositories,
        private CurrentHandOver $current,
        private NewestBuildStep $buildSteps,
        private Notices $notices,
    ) {
    }

    // Under one lock per task, taken without waiting, because the choice of the hand-over, the item check and its append, and the comment's read and post, must not interleave with a second hand-over of the same task.
    /**
     * @throws TaskNotHandedOver
     */
    public function handOver(HandedOverTask $task): void
    {
        $this->confirmIssueNumber($task);
        $lock = $this->locks->createLock($task->lockName());

        if (!$lock->acquire()) {
            throw TaskNotHandedOver::busy($task->project, $task->task);
        }

        try {
            $this->finished($this->decided($task));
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

    // Read under the lock, because a request that read the build step before a newer build and hand-over must neither add a second item nor key a new one on the older step; a hand-over recorded since the newest build step is this one, also one written before items named their build step (#4504, D2).
    /**
     * @throws TaskNotHandedOver
     */
    private function decided(HandedOverTask $task): HandedOverTask
    {
        $current = $this->current->of($task->project, $task->task);

        if ($current instanceof HandedOverTask) {
            return $current;
        }

        // Refused, not keyed on the newer step, because a recorded hand-over a build step has overtaken is one recovery chose before that build, and the new build's outcome is not decided yet.
        if ($this->ledger->newestOfKindAbout(LedgerEventKind::TaskHandedOver, $task->key()) instanceof RecordedEvent) {
            throw TaskNotHandedOver::superseded($task->project, $task->task);
        }

        $newest = $this->buildSteps->of($task->project, $task->task);

        return null === $newest ? $task : $task->keyedOn($newest);
    }

    /**
     * @throws TaskNotHandedOver
     */
    private function finished(HandedOverTask $task): void
    {
        // No push on a completed hand-over, not even after a failed one, because build steps are recorded without this lock: one landing after the last check clears the item, and a retried push would announce it after the new build. The failure stays recorded, and the Needs-you item still shows the owner the task.
        if ($this->isCompleted($task)) {
            $this->confirmStillCurrent($task);

            return;
        }

        $this->recordedAndWritten($task);
        $this->confirmStillCurrent($task);
        $this->ownerNotified($task);
        $this->completed($task);
    }

    private function isCompleted(HandedOverTask $task): bool
    {
        return $this->ledger->newestOfKindAbout(LedgerEventKind::HandOverCompleted, $task->key()) instanceof RecordedEvent;
    }

    // Read again after the item and before any forge write, because build steps are recorded without this lock: one recorded while the decision read the ledger clears the card, and labelling or commenting on that obsolete hand-over would reach the owner after the new build.
    /**
     * @throws TaskNotHandedOver
     */
    private function confirmStillCurrent(HandedOverTask $task): void
    {
        $newest = null === $task->buildStep ? null : $this->buildSteps->of($task->project, $task->task);
        $overtaken = null !== $newest && $newest !== $task->buildStep;

        if ($overtaken || $this->current->of($task->project, $task->task)?->key() !== $task->key()) {
            throw TaskNotHandedOver::superseded($task->project, $task->task);
        }
    }

    /**
     * @throws TaskNotHandedOver
     */
    private function recordedAndWritten(HandedOverTask $task): void
    {
        $this->itemRecorded($task);
        $this->confirmStillCurrent($task);
        $this->confirmRepository($task);
        $this->labelled($task);
        $this->commented($task);
    }

    // Not again when a row of the hand-over exists, because a second row would show the owner a second item for one outcome.
    /**
     * @throws TaskNotHandedOver
     */
    private function itemRecorded(HandedOverTask $task): void
    {
        if ($this->ledger->newestOfKindAbout(LedgerEventKind::TaskHandedOver, $task->key()) instanceof RecordedEvent) {
            return;
        }

        $this->appended(LedgerEventKind::TaskHandedOver, $task, ['cause' => $task->cause->value, 'change' => $task->change, 'head' => $task->head, 'build_step' => $task->buildStep]);
    }

    // Before either write, because the forge writes to the repository the project names now, and a project pointed elsewhere since the item would get the old issue number labelled and commented on in an unrelated repository. A project naming no repository is left to the label write, which then has nowhere to go and fails.
    /**
     * @throws TaskNotHandedOver
     */
    private function confirmRepository(HandedOverTask $task): void
    {
        $configured = $this->repositories->nameOf($task->project);

        if (null !== $configured && strtolower($configured) !== ChangeAddress::repository($task->change)) {
            throw TaskNotHandedOver::otherRepository($task->project, $task->task, $configured);
        }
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
    private function commented(HandedOverTask $task): void
    {
        $comment = new KeyedComment(sprintf('Intakt handed this task over (%s). It needs a person to decide what happens next.', $task->cause->value), $task->key());

        try {
            $this->comments->postOnce($task->project, $task->task, $comment);
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited $failure) {
            throw TaskNotHandedOver::notFinished($task->project, $task->task, 'the comment was not posted: '.$failure->getMessage());
        }
    }

    // Keyed by the hand-over, so a retry sends no second push once one was attempted; a failed push is recorded by Notices and not raised, because the Needs-you item already shows the owner the task.
    private function ownerNotified(HandedOverTask $task): void
    {
        $message = sprintf('Task #%d of %s needs you: %s.', $task->task, $task->project, $task->cause->value);
        $this->notices->send(new Notice(NoticeKind::Owner, $task->project, '#'.$task->task, $task->key(), $message));
    }

    /**
     * @throws TaskNotHandedOver
     */
    private function completed(HandedOverTask $task): void
    {
        $this->appended(LedgerEventKind::HandOverCompleted, $task, []);
    }

    /**
     * @param array<string, ?string> $fields
     *
     * @throws TaskNotHandedOver
     */
    private function appended(LedgerEventKind $kind, HandedOverTask $task, array $fields): void
    {
        $payload = json_encode(['project' => $task->project, 'task' => (string) $task->task, ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent($kind, $payload, $task->key()));

        if (!$appended->succeeded()) {
            throw TaskNotHandedOver::notRecorded($task->project, $task->task, (string) $appended->failure);
        }
    }
}
