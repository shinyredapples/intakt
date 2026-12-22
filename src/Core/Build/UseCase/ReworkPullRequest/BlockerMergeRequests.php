<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\BlockerMerge;
use Intakt\Core\Build\Contract\BlockerMergeRoute;
use Intakt\Core\Build\Contract\BlockerMerges;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Override;

// A hand-over is one blocker_merge_handed_over row of exactly one head under the pull request's rework subject, and an accepted rework that names its id in `release` spends it, so two requests start one merge of main.
final readonly class BlockerMergeRequests implements BlockerMerges
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    #[Override]
    public function record(BlockerMerge $merge, BlockerMergeRoute $route): bool
    {
        if ($this->isRecordedFor($merge->project, $merge->change, $merge->head)) {
            return true;
        }

        $payload = json_encode([
            'project' => $merge->project,
            'change' => $merge->change->value,
            'head' => $merge->head->hash,
            'blocker' => $merge->blocker->value,
            'merge_commit' => $merge->mergeCommit->hash,
            'route' => $route->value,
            'gate' => $merge->gate,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return $this->ledger->append(new LedgerEvent(LedgerEventKind::BlockerMergeHandedOver, $payload, ReworkRuns::subjectOfAddress($merge->change->value)))->succeeded();
    }

    #[Override]
    public function isRecordedFor(string $project, ChangeId $change, CommitId $head): bool
    {
        return [] !== $this->recordsOf($project, $change, $head);
    }

    public function excusedGateOf(string $project, OpenChange $change): ?string
    {
        $handOver = array_last($this->recordsOf($project, $change->id, $change->head));

        return $handOver instanceof RecordedEvent ? PayloadFields::of($handOver)->text('gate') : null;
    }

    #[Override]
    public function isOutstanding(string $project, OpenChange $change): bool
    {
        return $this->unspentOf($project, $change) instanceof RecordedEvent;
    }

    // Read under the decision lock, so only the one run it lets through merges main.
    public function unspentOf(string $project, OpenChange $change): ?RecordedEvent
    {
        $merge = $this->mergeOfMain($project, $change->id, $change->head);

        return $merge instanceof RecordedEvent && !$this->isSpent($merge) ? $merge : null;
    }

    public function spentOf(string $project, ChangeId $change, CommitId $head): ?RecordedEvent
    {
        $merge = $this->mergeOfMain($project, $change, $head);

        return $merge instanceof RecordedEvent && $this->isSpent($merge) ? $merge : null;
    }

    // One lock per hand-over, because the run that spends it is the only one that may hold it for long.
    public static function runLockOf(RecordedEvent $merge): string
    {
        return 'blocker-merge-run-'.$merge->id->toRfc4122();
    }

    // The blocker's merge commit a recorded hand-over names, checked again because the row is read back from storage.
    public static function mergeCommitOf(RecordedEvent $merge): ?CommitId
    {
        try {
            return new CommitId((string) PayloadFields::of($merge)->text('merge_commit'));
        } catch (CommitIdMalformed) {
            return null;
        }
    }

    /**
     * @return list<RecordedEvent>
     */
    private function recordsOf(string $project, ChangeId $change, CommitId $head): array
    {
        return array_values(array_filter(
            [...$this->ledger->readOfKindAbout(LedgerEventKind::BlockerMergeHandedOver, ReworkRuns::subjectOfAddress($change->value))],
            static function (RecordedEvent $recorded) use ($project, $change, $head): bool {
                $fields = PayloadFields::of($recorded);

                return $project === $fields->text('project') && ChangeAddress::sameChange((string) $fields->text('change'), $change->value) && $head->hash === $fields->text('head');
            },
        ));
    }

    private function mergeOfMain(string $project, ChangeId $change, CommitId $head): ?RecordedEvent
    {
        return array_last(array_values(array_filter(
            $this->recordsOf($project, $change, $head),
            static fn (RecordedEvent $recorded): bool => BlockerMergeRoute::MergeMain->value === PayloadFields::of($recorded)->text('route'),
        )));
    }

    private function isSpent(RecordedEvent $merge): bool
    {
        return array_any(
            [...$this->ledger->readOfKindAbout(LedgerEventKind::ReworkAccepted, (string) $merge->event->subject)],
            static fn (RecordedEvent $accepted): bool => $merge->id->toRfc4122() === PayloadFields::of($accepted)->text('release'),
        );
    }
}
