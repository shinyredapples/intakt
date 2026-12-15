<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Closure;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeReview;
use Intakt\Core\Review\Contract\ChangeReviewRequest;
use Intakt\Core\Review\Contract\ChangeReviews;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\HeadIdentity;
use Intakt\Core\Review\Contract\IgnoredProgress;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\ReviewProgress;
use Intakt\Core\Review\Contract\ReviewTerms;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\LocalGitForge\Contract\LocalGitForgeServices;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Contract\RepositoryNotFound;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalChangeDescription;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\PullRequestHeadFetch;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

// Lives in the forge plugin because it reads the change from a local repository, which the core review module may not reach; the command and the MCP tool share it.
final readonly class LocalChangeReview
{
    public function __construct(
        private Panels $panels,
        private ChangeReviews $reviews,
        private CleanupOnStop $onStop = new CleanupOnStop(),
        private LocalChangeDescription $description = new LocalChangeDescription(),
        // Optional, because only the pull request of a GitHub watch is fetched; a local branch is read as it is.
        private ?PullRequestHeadFetch $fetch = null,
        // Where a queued round's checkout is kept so it outlives a restart; null (system temp) is only for callers that build this class by hand.
        #[Autowire(param: LocalGitForgeServices::KEPT_SNAPSHOTS_DIRECTORY)]
        private ?string $keptDirectory = null,
    ) {
    }

    // Reviewed in a snapshot of the head rather than in the checkout, because the checkout may be switched or edited while the round runs, and a verdict counts only for what it reviewed.
    public function of(ReviewChangeInput $input, ReviewProgress $progress = new IgnoredProgress()): ChangeReview
    {
        return $this->ofChange($input, $this->changeOf($input), $progress);
    }

    // The branch's head and base, resolved once, so the probes line names the commits the review reads.
    public function changeOf(ReviewChangeInput $input): Change
    {
        return $this->forgeFor($input)->change(new ChangeId($input->change));
    }

    public function ofChange(ReviewChangeInput $input, Change $change, ReviewProgress $progress = new IgnoredProgress()): ChangeReview
    {
        $forge = $this->forgeFor($input);
        $request = $this->requestFor($forge, $input, $change);

        return $forge->withSnapshotOf($change->commits->head, fn (string $snapshot): ChangeReview => $this->onStop->during(
            static fn () => $forge->removeSnapshot($snapshot),
            fn (): ChangeReview => $this->reviews->review($request($snapshot), $progress),
        ));
    }

    public function startOf(ReviewChangeInput $input): string
    {
        $forge = $this->forgeFor($input);

        return $this->start($forge, $input, $forge->change(new ChangeId($input->change)))->roundId;
    }

    public function startAt(ReviewChangeInput $input, CommitId $head): QueuedRound
    {
        $forge = $this->forgeFor($input);

        $change = $forge->changeAt(new ChangeId($input->change), $head);
        $this->refuseEmptyPullRequest($input, $change);

        return $this->start($forge, $input, $change);
    }

    // An open pull request with no diff has nothing to review: that is a fault of the review's input, so it fails the start instead of reaching a panel that would judge the empty patch.
    private function refuseEmptyPullRequest(ReviewChangeInput $input, Change $change): void
    {
        if (null !== ChangeAddress::pullRequestNumber($input->change) && '' === trim($change->diff->patch)) {
            throw new ForgeReadFailed(\sprintf('The review input is empty: the diff of %s at %s has no changes to review.', $input->change, $change->commits->head->hash));
        }
    }

    public function identityAt(ReviewChangeInput $input, CommitId $head, CommitId $reviewed): HeadIdentity
    {
        $forge = $this->forgeFor($input);
        $change = $forge->changeAt(new ChangeId($input->change), $head);

        return new HeadIdentity($this->identityOf($input, $change, $this->panelFor($forge, $input, $change)), $forge->headMoveSince($reviewed, $change));
    }

    public function stop(): void
    {
        $this->onStop->stop();
    }

    private function forgeFor(ReviewChangeInput $input): LocalGitForge
    {
        return new LocalGitForge(
            LocalRepository::existingAt($input->repository, $input->base),
            new NameStatusParser(),
            fetch: $this->fetch,
            keptDirectory: $this->keptDirectory,
        );
    }

    // Queues the next round without waiting, so the snapshot outlives this call: RemoveKeptSnapshot removes it once the round is judged, DiscardQueuedRoundHandler when the caller's transaction rolls the round back, and this call when the round cannot be queued.
    private function start(LocalGitForge $forge, ReviewChangeInput $input, Change $change): QueuedRound
    {
        $request = $this->requestFor($forge, $input, $change);
        $snapshot = $forge->keepSnapshotOf($change->commits->head);

        try {
            return new QueuedRound($this->reviews->start($request($snapshot)), $snapshot, $input->labels ?? new Labels());
            // Boundary: removes the snapshot and rethrows the start failure (unless removal itself throws), because no queued round owns it once the start failed.
        } catch (Throwable $failure) {
            $forge->removeSnapshot($snapshot);

            throw $failure;
        }
    }

    /**
     * @return Closure(string): ChangeReviewRequest
     */
    private function requestFor(LocalGitForge $forge, ReviewChangeInput $input, Change $change): Closure
    {
        $panel = $this->panelFor($forge, $input, $change);
        $identity = $this->identityOf($input, $change, $panel);
        $round = new RequestedRound($input->change, $input->round, new ChangeSource($this->absolute($input->repository), $input->base), $input->labels ?? new Labels());

        return static fn (string $snapshot): ChangeReviewRequest => new ChangeReviewRequest($input->project, $snapshot, $input->task, $change->diff->patch, $round, $identity, $panel);
    }

    private function panelFor(LocalGitForge $forge, ReviewChangeInput $input, Change $change): Panel
    {
        return $this->panels->panelForChange($input->project, $this->description->of($forge, $change, $input->labels ?? new Labels()));
    }

    private function identityOf(ReviewChangeInput $input, Change $change, Panel $panel): VerdictIdentity
    {
        return new VerdictIdentity($change->commits, ReviewTerms::of($input->task, $input->checkCommand, $panel));
    }

    // Resolved, because the dashboard starts the next round from its own working directory, where a relative path names another repository.
    private function absolute(string $repository): string
    {
        $resolved = realpath($repository);

        return false === $resolved ? throw RepositoryNotFound::at($repository) : $resolved;
    }
}
