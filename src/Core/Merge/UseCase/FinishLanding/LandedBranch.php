<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\FinishLanding;

use Intakt\Core\BranchCleanup\Contract\CleanupBounds;
use Intakt\Core\Git\Contract\BranchArchive;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BranchNotArchived;
use Intakt\Core\Git\Contract\MirroredHead;
use Intakt\Core\Merge\Domain\LandedBranchDecision;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Merge\Infrastructure\LandingAttempts;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\LandingReads;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

// Deleted only after the forge reports the pull request merged, because a branch deleted before that can close a landed pull request as unmerged (docs/design/05-architecture/08-merge.md, branch cleanup).
final readonly class LandedBranch
{
    private const string REPORTED_WITHIN = '5 minutes';

    /**
     * @param iterable<ProjectForgeBranches> $forges
     */
    public function __construct(
        private LandingReads $reads,
        private TaskComments $comments,
        private BranchArchive $archive,
        #[AutowireIterator(ProjectForgeBranches::class)]
        private iterable $forges,
        private CleanupBounds $bounds,
        private LandingAttempts $attempts,
        private ClockInterface $clock,
    ) {
    }

    // The project's own rule before the forge is asked, because a person's branch stays whether or not the merge is reported, and a comment would only tell them about a cleanup they never asked for.
    /**
     * @throws BranchNotArchived
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws LandingUnfinished
     */
    public function deleteOrKeep(LandingAttempt $landed): void
    {
        if (!$this->bounds->mayTouch($landed->project, $landed->branch)) {
            return;
        }

        match ($landed->branchDecision ?? $this->decided($landed)) {
            LandedBranchDecision::Delete => $this->delete($landed),
            LandedBranchDecision::Keep => $this->sayWhatLanded($landed),
        };
    }

    // Stored before it is carried out, because a job killed after the comment must keep the branch the comment calls kept. Past the bound the forge is not even asked, because only a report seen within it may delete.
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws LandingUnfinished
     */
    private function decided(LandingAttempt $landed): LandedBranchDecision
    {
        $decision = $this->clock->now() < $landed->settledAt?->modify('+'.self::REPORTED_WITHIN) ? $this->deletedOnceReported($landed) : LandedBranchDecision::Keep;
        $this->attempts->decideBranch($landed, $decision);

        return $decision;
    }

    private function deletedOnceReported(LandingAttempt $landed): LandedBranchDecision
    {
        return BranchChangeState::Merged === $this->reads->pullRequestOf($landed->project, new ChangeId($landed->change))->state
            ? LandedBranchDecision::Delete
            : throw LandingUnfinished::untilReportedMerged($landed->change);
    }

    // Archived first, because every deleted branch must stay restorable. A branch that is gone, moved on or carries another pull request is left as it is.
    private function delete(LandingAttempt $landed): void
    {
        $forge = $this->forgeOf($landed->project);
        $branch = array_find($forge->branches(), static fn (ForgeBranch $listed): bool => $listed->name === $landed->branch);
        if (!$branch instanceof ForgeBranch || $branch->head->hash !== $landed->head || !$branch->isDeletable() || BranchChangeState::Merged !== $forge->changeOf($branch)?->state) {
            return;
        }

        $this->archive->archive(new MirroredHead($landed->project, new BranchHead($branch->name, $branch->head->hash)));
        $forge->delete($branch);
    }

    private function forgeOf(string $project): ForgeBranches
    {
        foreach ($this->forges as $forge) {
            $branches = $forge->of($project);
            if ($branches instanceof ForgeBranches) {
                return $branches;
            }
        }

        throw new ForgeReadFailed(sprintf('The project "%s" has no watch section that names its forge.', $project));
    }

    private function sayWhatLanded(LandingAttempt $landed): void
    {
        $number = ChangeAddress::pullRequestNumber($landed->change) ?? throw new ForgeWriteFailed(sprintf('%s is no pull request that takes a comment.', $landed->change));

        $this->comments->postOnce($landed->project, (int) $number, new KeyedComment(sprintf('%s landed on `%s`, but Intakt did not see this pull request reported as merged within %s. The branch `%s` is kept.', $landed->head, $landed->mainBranch, self::REPORTED_WITHIN, $landed->branch), 'landed-'.$landed->head));
    }
}
