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
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Symfony\Component\Uid\Uuid;
use Throwable;

// Decided per review from the install's setting, so an install without a container engine keeps reviewing in its own process, without probes.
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

        return new JobReview($commits->head, $role, $this->jobs, JobReview::LONGEST_SECONDS, new JobProbes($this->targetOf($round, $commits), $reviewer->toRfc4122()));
    }

    // At the round's head with its base as the harness; none without a recorded repository, or unless the author is trusted at this head, because a probe runs the head's code as a boot does (BootGate).
    private function targetOf(ReviewRound $round, CommitRange $commits): ?ProbeTarget
    {
        $source = $this->sourceOf($round->id()->toRfc4122());

        return $source instanceof ChangeSource && $this->trusted($round, $commits) ? new ProbeTarget(new BootAt($round->project(), $source, $commits->head, self::NO_IMAGE), $commits->base) : null;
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

    private function trusted(ReviewRound $round, CommitRange $commits): bool
    {
        try {
            return $this->authors->isAuthorTrusted(new ChangeId($round->change()), $commits->head);
            // Boundary: a check that throws counts as untrusted, so probes are refused and the review goes on.
        } catch (Throwable) {
            return false;
        }
    }
}
