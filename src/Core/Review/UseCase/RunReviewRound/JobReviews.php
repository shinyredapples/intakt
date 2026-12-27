<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Core\Review\Contract\ProbeTarget;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Symfony\Component\Uid\Uuid;
use Throwable;

// Decided per review, so an install without a container engine keeps reviewing in its own process, without probes.
final readonly class JobReviews
{
    // The probe runs in the local sandbox, not in a job, so no image names its tools.
    private const string NO_IMAGE = '';

    public function __construct(
        private ContainerEngine $engine,
        private JobReviewer $jobs,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private AuthorTrust $authors,
    ) {
    }

    // Probes of their own for each reviewer's review, kept by its id, because two reviewers of a panel can share a role.
    public function of(ReviewRound $round, string $role, Uuid $reviewer): ?JobReview
    {
        if (!$this->engine->isConfigured()) {
            return null;
        }

        $commits = $round->identity()->commits;

        return $this->at($commits, $role, new JobProbes($this->targetOf($round, $commits), $reviewer->toRfc4122()));
    }

    // At the commit that landed, with main before it as the harness and a probe budget of the run's own, because the reviewer's budget of the round may be spent. Whether probes run is still asked of the reviewed head, because the landed commit is that head on main and nobody else's code.
    public function ofLanded(RoundReviewer $reviewer, CommitRange $landed, Uuid $run): ?JobReview
    {
        if (!$this->engine->isConfigured()) {
            return null;
        }

        return $this->at($landed, $reviewer->roleName(), new JobProbes($this->targetOf($reviewer->round(), $landed), $run->toRfc4122()));
    }

    private function at(CommitRange $commits, string $role, JobProbes $probes): JobReview
    {
        return new JobReview($commits->head, $role, $this->jobs, JobReview::LONGEST_SECONDS, $probes);
    }

    // None without a recorded repository or a trusted author at the round's head, because a probe runs the head's code as a boot does (BootGate).
    private function targetOf(ReviewRound $round, CommitRange $commits): ?ProbeTarget
    {
        $source = $this->sourceOf($round->id()->toRfc4122());

        return $source instanceof ChangeSource && $this->trusted($round) ? new ProbeTarget(new BootAt($round->project(), $source, $commits->head, self::NO_IMAGE), $commits->base) : null;
    }

    // From the round's review_started, because the stored round keeps no repository.
    private function sourceOf(string $roundId): ?ChangeSource
    {
        foreach ($this->ledger->readOfKindsMentioning(new Mentions($roundId), LedgerEventKind::ReviewStarted) as $recorded) {
            $started = $this->payloads->of($recorded, ReviewStarted::class);

            if ($started instanceof ReviewStarted && $roundId === $started->round && null !== $started->repository && null !== $started->base) {
                return new ChangeSource($started->repository, $started->base);
            }
        }

        return null;
    }

    private function trusted(ReviewRound $round): bool
    {
        try {
            return $this->authors->isAuthorTrusted(new ChangeId($round->change()), $round->identity()->commits->head);
            // Boundary: a check that throws counts as untrusted, so probes are refused and the review goes on.
        } catch (Throwable) {
            return false;
        }
    }
}
