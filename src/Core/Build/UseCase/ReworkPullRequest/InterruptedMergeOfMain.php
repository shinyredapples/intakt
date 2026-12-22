<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\InterruptedMerges;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\HandOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Build\UseCase\HandOverTask\TaskNotHandedOver;
use Intakt\Core\Build\UseCase\HandOverTask\UnfinishedHandOvers;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

// The run holds its lock from before its accepted row until it ends, so an accepted row whose lock is free is a run that ended or was killed.
final readonly class InterruptedMergeOfMain implements InterruptedMerges
{
    public function __construct(
        private BlockerMergeRequests $merges,
        private LockFactory $locks,
        private Ledger $ledger,
        private ChangeHeads $heads,
        private TaskOfChange $tasks,
        private NewestBuildStep $buildSteps,
        private UnfinishedHandOvers $unfinished,
        private HandOverTask $handOver,
        private LoggerInterface $logger,
    ) {
    }

    #[Override]
    public function handOver(string $project, ChangeId $change, CommitId $head): void
    {
        $merge = $this->merges->spentOf($project, $change, $head);
        $run = $merge instanceof RecordedEvent ? $this->locks->createLock(BlockerMergeRequests::runLockOf($merge), ttl: null) : null;

        if (true !== $run?->acquire()) {
            return;
        }

        try {
            $task = $this->isHandedOver($project, $change, $head) ? $this->unfinishedOf($project, $change) : $this->interruptedOf($project, $change, $head);

            if ($task instanceof HandedOverTask) {
                $this->handOver->handOver($task);
            }
        } catch (TaskNotHandedOver|ForgeReadFailed|ForgeRateLimited $failure) {
            $this->logger->warning('Could not hand over a merge of main that was cut off, so the next look tries again: {reason}', ['project' => $project, 'change' => $change->value, 'reason' => $failure->getMessage()]);
        } finally {
            $run->release();
        }
    }

    private function isHandedOver(string $project, ChangeId $change, CommitId $head): bool
    {
        return array_any(
            [...$this->ledger->readOfKindsMentioning(new Mentions('"head":"'.$head->hash.'"'), LedgerEventKind::TaskHandedOver)],
            static function (RecordedEvent $recorded) use ($project, $change, $head): bool {
                $task = HandedOverTask::recordedIn($recorded);

                return OutcomeCause::BlockerMerge === $task?->cause && $project === $task->project && $head->hash === $task->head && ChangeAddress::sameChange($task->change, $change->value);
            },
        );
    }

    private function unfinishedOf(string $project, ChangeId $change): ?HandedOverTask
    {
        return array_first($this->unfinished->ofPullRequest($project, (int) ChangeAddress::pullRequestNumber($change->value)));
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function interruptedOf(string $project, ChangeId $change, CommitId $head): ?HandedOverTask
    {
        // The ledger first, because the forge can still answer the old head right after a push; the forge too, because a run can be killed between its push and the record.
        if (!$this->isLastPushed($project, $head) || !$this->heads->isHeadOf($project, $change, $head)) {
            return null;
        }

        $task = $this->tasks->issueOf($project, $change);

        return null === $task ? null : new HandedOverTask($project, $task, OutcomeCause::BlockerMerge, $change->value, $head->hash, $this->buildSteps->of($project, $task));
    }

    private function isLastPushed(string $project, CommitId $head): bool
    {
        $last = [];
        $mentions = new Mentions('"project":'.json_encode($project, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        foreach ($this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::BranchPushed) as $pushed) {
            $fields = PayloadFields::of($pushed);

            if ($project === $fields->text('project')) {
                $last[(string) $fields->text('branch')] = $fields->text('head');
            }
        }

        return in_array($head->hash, $last, true);
    }
}
