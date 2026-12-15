<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Contract\ProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Domain\CancelledStatus;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Psr\Log\LoggerInterface;

// Published by the watcher, because a cancelled head gets no round, so no verdict of Review ever names it and a loop that waits for intakt/review would wait for good.
final readonly class CancelledHeadStatus
{
    private const string TOKEN_PREFIX = 'ci-cancelled-';

    public function __construct(
        private ProjectModes $modes,
        private HandedOverChanges $handed,
        private ForgeWrites $forge,
        private StartedRounds $rounds,
        private EntityManagerInterface $entities,
        private LoggerInterface $logger,
    ) {
    }

    // Until the forge takes it, because a cancelled head is read every interval (#4780), so a refused write is sent again on its next read, while a head whose status was taken is not posted again.
    public function publishFor(string $project, HeadDecision $decision): void
    {
        if (HeadAdmission::CiCancelled !== $decision->admission || !$this->isPublishedFor($project, $decision->change)) {
            return;
        }

        // A head with a round has its status from Review, whose withdrawal names the cancellation, so a second status would race it.
        if ($this->rounds->roundAt($project, $decision->change) instanceof StartedRound) {
            return;
        }

        $taken = $this->entities->find(CancelledStatus::class, ['project' => $project, 'change' => $decision->change->id->value]);
        if (true === $taken?->isOn($project, $decision->change)) {
            return;
        }

        try {
            $published = $this->forge->publishVerdict($project, $decision->change->id, $this->statusOf($project, $decision->change));
        } catch (ForgeWriteFailed $refused) {
            // Logged, not thrown, because the head's decision is already recorded, so a refused status is no failure of the head and must not count toward its hand-over or the install-wide back-off.
            $this->logger->warning('The cancelled intakt/review status of pull request {change} of {project} on {head} was refused, it is sent again on the next tick: {reason}', ['change' => $decision->change->id->value, 'project' => $project, 'head' => $decision->change->head->hash, 'reason' => $refused->getMessage()]);

            return;
        }

        if ($published) {
            $this->remember($project, $decision->change, $taken);
        }
    }

    // By the rule Review publishes its verdicts with, so the loop gets the status on exactly the heads it gets a review on.
    private function isPublishedFor(string $project, OpenChange $change): bool
    {
        return ProjectMode::ReviewerForLoop === $this->modes->of($project) || $this->handed->isHandedToIntakt($project, $change->id->value);
    }

    // Pinned to the decided head, so a push after the head was confirmed leaves the new head without a status it did not earn; no comment, because there is no review to explain.
    private function statusOf(string $project, OpenChange $change): PublishedVerdict
    {
        return new PublishedVerdict($change->head, HeadStatus::Failure, WatcherLedger::CI_CANCELLED_REASON, null, $this->tokenOf($project, $change));
    }

    // From the project, the pull request and the head as a JSON list, so no two heads share a token and the forge's lock and marker stay apart from a round's.
    private function tokenOf(string $project, OpenChange $change): ReviewToken
    {
        return new ReviewToken(self::TOKEN_PREFIX.hash('sha256', json_encode([$project, $change->id->value, $change->head->hash], JSON_THROW_ON_ERROR)));
    }

    private function remember(string $project, OpenChange $change, ?CancelledStatus $taken): void
    {
        if ($taken instanceof CancelledStatus) {
            $taken->publishedOn($change);
        } else {
            $this->entities->persist(new CancelledStatus($project, $change));
        }

        $this->entities->flush();
    }
}
