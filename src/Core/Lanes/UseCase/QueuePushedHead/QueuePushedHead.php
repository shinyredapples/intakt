<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\QueuePushedHead;

use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\PushedCommit;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

// Due at once, so the lane's next turn looks at the pushed head's CI first thing.
final readonly class QueuePushedHead implements ReviewLaneQueue
{
    // A head sent back is looked at again only after a push replaces it, which makes it due at once; until then a green look would mark it finished again.
    private const int LOOK_AGAIN_AFTER_SENT_BACK_SECONDS = 31_536_000;

    public function __construct(
        private ReviewLaneHeads $heads,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private LandingQueue $landing,
    ) {
    }

    // A pushed head replaces the change's approved one, which stops being ready to land, so its place in the landing queue, or the landing slot it holds, goes to the next ready head. The same commit queued again keeps its place, and the landing turn's own clean merge of main is no new head to review. Landing decides both under its slot lock, so a merge recorded meanwhile is either kept or reviewed, never both.
    public function queue(string $project, ChangeId $change, CommitId $head): void
    {
        try {
            $this->landing->receivePush(new PushedCommit($project, $change, $head), fn () => $this->heads->queue(new PushedHead($project, $change, $head), $this->clock->now()));
        } catch (LandingNotChanged $failure) {
            $this->logger->error('Could not queue a pushed head in the review lane.', ['project' => $project, 'change' => $change->value, 'head' => $head->hash, 'exception' => $failure]);

            throw $failure;
        }
    }

    public function releaseClosed(string $project, array $open): array
    {
        try {
            return $this->landing->releaseClosed($project, $open);
        } catch (LandingNotChanged $failure) {
            $this->logger->error('Could not release closed pull requests from landing.', ['project' => $project, 'exception' => $failure]);

            throw $failure;
        }
    }

    public function requeueUnlessSuperseded(string $project, ChangeId $change, CommitId $head): void
    {
        try {
            $this->heads->queueUnlessQueued(new PushedHead($project, $change, $head), $this->clock->now());
        } catch (Exception $failure) {
            $this->logger->error('Could not queue a stale round\'s head again in the review lane.', ['project' => $project, 'change' => $change->value, 'head' => $head->hash, 'exception' => $failure]);

            throw $failure;
        }
    }

    public function clearFinishedMarkOfRedHead(string $project, ChangeId $change, CommitId $head): void
    {
        $this->heads->clearFinishedMarkDueBy(new PushedHead($project, $change, $head), $this->clock->now());
    }

    public function handBackFailedBoot(string $project, OpenChange $head, string $reason): void
    {
        $this->heads->handBackFailedBoot(new PushedHead($project, $head->id, $head->head), $this->sentBackUntil(), $reason);
    }

    public function startWaitForMain(string $project, OpenChange $head): void
    {
        $this->heads->startWaitForMain(new PushedHead($project, $head->id, $head->head));
    }

    public function endWaitForMain(string $project, OpenChange $head): void
    {
        $this->heads->endWaitForMain(new PushedHead($project, $head->id, $head->head));
    }

    private function sentBackUntil(): DateTimeImmutable
    {
        return $this->clock->now()->modify(sprintf('+%d seconds', self::LOOK_AGAIN_AFTER_SENT_BACK_SECONDS));
    }
}
