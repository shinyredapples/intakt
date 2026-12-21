<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Closure;
use Intakt\Core\Build\Contract\BlockerMerge;
use Intakt\Core\Build\Contract\BlockerMergeRoute;
use Intakt\Core\Build\Contract\BlockerMerges;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use NoDiscard;
use Psr\Log\LoggerInterface;

// Ends the hold of a red head once the blocker that held it merged: its red runs tested a main without the fix, so it takes one merge of main instead of a rework, and the merged head brings the fix into every later run by construction (docs/design/05-architecture/08-merge.md#blockers).
final readonly class MergeMainAfterBlocker
{
    public function __construct(
        private BlockerMarks $marks,
        private CiGateEvidence $evidence,
        private ChangeHeads $changes,
        private IssueOfChange $issues,
        private BlockerMerges $merges,
        private TaskComments $comments,
        private ReviewLaneHeads $heads,
        private LoggerInterface $logger,
        private Ledger $ledger,
    ) {
    }

    // True keeps the head queued: it was handed on, another look holds the claim, or a push replaces it; false sends it back as usual, because nothing else may excuse its red CI.
    #[NoDiscard]
    public function __invoke(ReviewLaneHead $red, int $look): bool
    {
        if (null === $red->heldBy) {
            return $this->merges->isRecordedFor($red->project, new ChangeId($red->change), $red->commitId());
        }

        try {
            $merge = $this->mergeOf($red);
            if (!$merge instanceof BlockerMerge) {
                return false;
            }
            if (!$this->changes->isHeadOf($red->project, $merge->change, $merge->head)) {
                $this->logger->info('A held red head moved on, so it waits for its replacement.', $this->contextOf($red));

                return true;
            }
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ChangeIdEmpty $failure) {
            $this->logger->warning('Could not tell whether the blocker that held a red head merged, so it goes back as usual: {reason}', [...$this->contextOf($red), 'reason' => $failure->getMessage()]);

            return false;
        }

        return $this->isPushedHere($red, $merge) ? $this->claimed($red, $look, fn (): bool => $this->merges->record($merge, BlockerMergeRoute::MergeMain)) : $this->noticed($red, $look, $merge);
    }

    // The blocker first, because it costs one read and the logs are read only once it merged; a head that now fails more than the audit takes its ordinary path.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     * @throws ChangeIdEmpty
     */
    private function mergeOf(ReviewLaneHead $red): ?BlockerMerge
    {
        $blocker = new ChangeId((string) $red->heldBy);
        $mergeCommit = $this->marks->mergeCommitOf($red->project, $blocker);
        if (!$mergeCommit instanceof CommitId) {
            $this->logger->info('The blocker that held a red head did not merge, so the head goes back as usual.', [...$this->contextOf($red), 'blocker' => $red->heldBy]);

            return null;
        }

        $change = new ChangeId($red->change);
        if (MarkConfirmedBlocker::ADVISORY_GATE !== $this->evidence->soleFailedGateOf($red->project, $change, $red->commitId())) {
            return null;
        }

        return new BlockerMerge($red->project, $change, $red->commitId(), $blocker, $mergeCommit);
    }

    /**
     * @return array{project: string, change: string, head: string}
     */
    private function contextOf(ReviewLaneHead $red): array
    {
        return ['project' => $red->project, 'change' => $red->change, 'head' => $red->head];
    }

    // The pull request opened by a build of this install and this very head pushed by one, because a commit someone else pushed onto Intakt's branch is no head Intakt's builder may take over.
    private function isPushedHere(ReviewLaneHead $red, BlockerMerge $merge): bool
    {
        if (null === $this->issues->issueOf($red->project, $merge->change)) {
            return false;
        }

        $mentions = new Mentions('"head":'.json_encode($red->head, JSON_THROW_ON_ERROR));

        return array_any(
            [...$this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::BranchPushed)],
            static function (RecordedEvent $pushed) use ($red): bool {
                $fields = PayloadFields::of($pushed);

                return $red->project === $fields->text('project') && $red->head === $fields->text('head');
            },
        );
    }

    // The claim and its record in one transaction, so of two looks only one hands the head on and a record that fails leaves the hold for the next look.
    /**
     * @param Closure(): bool $record
     */
    private function claimed(ReviewLaneHead $red, int $look, Closure $record): bool
    {
        if ($this->heads->atomically(fn (): bool => $this->heads->claimBlockerMerge($red, $look) && $record())) {
            $this->logger->info('The blocker that held a red head merged, so the head was handed on.', [...$this->contextOf($red), 'blocker' => $red->heldBy]);
        }

        return true;
    }

    // Keyed by the head and posted before the claim, so a look that fails after the post posts nothing again and a notice that cannot be posted leaves the head held for the next look.
    private function noticed(ReviewLaneHead $red, int $look, BlockerMerge $merge): bool
    {
        $number = ChangeAddress::pullRequestNumber($red->change);

        try {
            if (null !== $number) {
                $this->comments->postOnce($red->project, (int) $number, new KeyedComment(self::noticeOf($merge), 'blocker-merged-'.$red->head));
            }
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited $failure) {
            $this->logger->warning('Could not post the notice that the blocker of a held pull request merged, so it stays held and the next look tries again.', [...$this->contextOf($red), 'reason' => $failure->getMessage()]);

            return true;
        }

        return $this->claimed($red, $look, fn (): bool => $this->merges->record($merge, BlockerMergeRoute::Notice));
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
