<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Closure;
use Intakt\Core\Build\Contract\BlockerMerge;
use Intakt\Core\Build\Contract\BlockerMergeRoute;
use Intakt\Core\Build\Contract\BlockerMerges;
use Intakt\Core\Build\Contract\InterruptedMerges;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\Opening;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use NoDiscard;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

// Ends the hold of a red head once the blocker that held it merged, because its red runs tested a main without the fix (docs/design/05-architecture/08-merge.md#blockers).
final readonly class MergeMainAfterBlocker
{
    private const string NOTICE_LOCK = 'lanes.blocker_notice.';

    public function __construct(
        private BlockerMarks $marks,
        private ChangeHeads $changes,
        private IssueOfChange $issues,
        private BlockerMerges $merges,
        private InterruptedMerges $interrupted,
        private TaskComments $comments,
        private ReviewLaneHeads $heads,
        private LoggerInterface $logger,
        private Ledger $ledger,
        private LockFactory $locks,
    ) {
    }

    /**
     * @throws ChangeIdEmpty
     */
    #[NoDiscard]
    public function isHandedOn(ReviewLaneHead $red): bool
    {
        return $this->merges->isRecordedFor($red->project, new ChangeId($red->change), $red->commitId());
    }

    // Asked at every look, so a merge of main that was killed reaches the Maintainer though nothing else touches its head.
    /**
     * @throws ChangeIdEmpty
     */
    public function handOverIfInterrupted(ReviewLaneHead $handedOn): void
    {
        $this->interrupted->handOver($handedOn->project, new ChangeId($handedOn->change), $handedOn->commitId());
    }

    // Only for a held head that still fails only the audit. True keeps it queued: it was handed on, another look holds the claim, or a push replaces it; false sends it back as usual, because nothing else may excuse its red CI.
    #[NoDiscard]
    public function __invoke(ReviewLaneHead $held, int $look): bool
    {
        try {
            $merge = $this->mergeOf($held);
            if (!$merge instanceof BlockerMerge) {
                return false;
            }
            if (!$this->changes->isHeadOf($held->project, $merge->change, $merge->head)) {
                $this->logger->info('A held red head moved on, so it waits for its replacement.', $this->contextOf($held));

                return true;
            }
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ChangeIdEmpty $failure) {
            $this->logger->warning('Could not tell whether the blocker that held a red head merged, so it goes back as usual: {reason}', [...$this->contextOf($held), 'reason' => $failure->getMessage()]);

            return false;
        }

        return $this->isPushedHere($held, $merge) ? $this->claimed($held, $look, fn (): bool => $this->merges->record($merge, BlockerMergeRoute::MergeMain)) : $this->noticed($held, $look, $merge);
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     * @throws ChangeIdEmpty
     */
    private function mergeOf(ReviewLaneHead $held): ?BlockerMerge
    {
        $blocker = new ChangeId((string) $held->heldBy);
        $mergeCommit = $this->marks->mergeCommitOf($held->project, $blocker);
        if (!$mergeCommit instanceof CommitId) {
            $this->logger->info('The blocker that held a red head did not merge, so the head goes back as usual.', [...$this->contextOf($held), 'blocker' => $held->heldBy]);

            return null;
        }

        return new BlockerMerge($held->project, new ChangeId($held->change), $held->commitId(), $blocker, $mergeCommit, MarkConfirmedBlocker::ADVISORY_GATE);
    }

    /**
     * @return array{project: string, change: string, head: string}
     */
    private function contextOf(ReviewLaneHead $red): array
    {
        return ['project' => $red->project, 'change' => $red->change, 'head' => $red->head];
    }

    // This very head on this pull request's own branch, because a commit someone else put there, also one Intakt pushed to another branch, is no head its builder may take over.
    private function isPushedHere(ReviewLaneHead $held, BlockerMerge $merge): bool
    {
        $branch = null === $this->issues->issueOf($held->project, $merge->change) ? null : $this->branchOf($held);

        return null !== $branch && array_any(
            $this->recordsOf(LedgerEventKind::BranchPushed, $held),
            static fn (PayloadFields $pushed): bool => $held->head === $pushed->text('head') && $branch === $pushed->text('branch'),
        );
    }

    // The newest opening's, because the rework that merges main builds on that one; none without a `created` one, because the rework refuses a pull request this install only updated, and a merge handed to it would stay outstanding for good.
    private function branchOf(ReviewLaneHead $held): ?string
    {
        $openings = array_filter(
            $this->recordsOf(LedgerEventKind::ChangeOpened, $held),
            static fn (PayloadFields $opened): bool => ChangeAddress::sameChange((string) $opened->text('change'), $held->change),
        );

        return array_any($openings, static fn (PayloadFields $opened): bool => Opening::Created->value === $opened->text('opening')) ? array_last($openings)?->text('branch') : null;
    }

    /**
     * @return list<PayloadFields>
     */
    private function recordsOf(LedgerEventKind $kind, ReviewLaneHead $held): array
    {
        $mentions = new Mentions('"project":'.json_encode($held->project, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $records = array_map(PayloadFields::of(...), [...$this->ledger->readOfKindsMentioning($mentions, $kind)]);

        return array_values(array_filter($records, static fn (PayloadFields $fields): bool => $held->project === $fields->text('project')));
    }

    // The claim and its record in one transaction, so of two looks only one hands the head on and a record that fails leaves the hold for the next look.
    /**
     * @param Closure(): bool $record
     */
    private function claimed(ReviewLaneHead $held, int $look, Closure $record): bool
    {
        if ($this->heads->atomically(fn (): bool => $this->heads->claimBlockerMerge($held, $look) && $record())) {
            $this->logger->info('The blocker that held a red head merged, so the head was handed on.', [...$this->contextOf($held), 'blocker' => $held->heldBy]);
        }

        return true;
    }

    // Under a lock of the head from the check to the claim, because two looks could both find the keyed comment absent; not waited for, because the look that holds it decides, and this one finds the head due again next turn.
    private function noticed(ReviewLaneHead $held, int $look, BlockerMerge $merge): bool
    {
        $lock = $this->locks->createLock(self::NOTICE_LOCK.hash('sha256', json_encode([$held->project, $held->change, $held->head], JSON_THROW_ON_ERROR)));
        if (!$lock->acquire()) {
            return true;
        }

        try {
            return $this->noticedAlone($held, $look, $merge);
        } finally {
            $lock->release();
        }
    }

    // Keyed by the head and posted before the claim, so a look that fails after the post posts nothing again and a notice that cannot be posted leaves the head held for the next look; never by an outrun look, because the newer one may have found another failure.
    private function noticedAlone(ReviewLaneHead $held, int $look, BlockerMerge $merge): bool
    {
        if (!$this->heads->isLatestLook($held, $look)) {
            return true;
        }

        $number = ChangeAddress::pullRequestNumber($held->change);

        try {
            if (null !== $number) {
                $this->comments->postOnce($held->project, (int) $number, new KeyedComment(self::noticeOf($merge), 'blocker-merged-'.$held->head));
            }
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited $failure) {
            $this->logger->warning('Could not post the notice that the blocker of a held pull request merged, so it stays held and the next look tries again.', [...$this->contextOf($held), 'reason' => $failure->getMessage()]);

            return true;
        }

        return $this->claimed($held, $look, fn (): bool => $this->merges->record($merge, BlockerMergeRoute::Notice));
    }

    // The blocker by its number only, because its address comes from Intakt's own record and the rest of the text is fixed.
    private static function noticeOf(BlockerMerge $merge): string
    {
        $blocker = ChangeAddress::pullRequestNumber($merge->blocker->value) ?? 'the blocker';

        return sprintf(
            "This pull request failed only the check that blocker #%s fixes, and that fix merged into main as %s. Its red run tested main without the fix, so Intakt does not send it back for that failure.\n\nMerge main into the branch and push: Intakt reviews the new head as usual.",
            $blocker,
            $merge->mergeCommit->hash,
        );
    }
}
