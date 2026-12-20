<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\AdmitHeads;

use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Watcher\Domain\AdmissionDecision;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

final readonly class AdmitHeads
{
    private const int READ_AGAIN_AFTER_SECONDS = 60;

    public function __construct(
        private HeadChecks $forge,
        private ChangeHeads $changes,
        private AdmissionDecision $decision,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ReviewLaneQueue $lane,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws Exception
     */
    public function __invoke(string $project, OpenChange $change): HeadDecision
    {
        $ci = $this->forge->ciStateOf($project, $change->head);

        if (!$ci->head->equals($change->head)) {
            throw new ForgeReadFailed('The forge answered the CI state of another head.');
        }

        $admission = $this->decision->admissionOf($this->judged($project, $change, $ci));

        // Confirmed, because a push after the listing cancels this run and replaces it on the new head.
        if (HeadAdmission::CiCancelled === $admission && !$this->isStillTheHeadOf($project, $change)) {
            $admission = HeadAdmission::Pending;
            $this->logger->info('A cancelled head moved on, so it waits.', ['project' => $project, 'change' => $change->id->value, 'head' => $change->head->hash]);
        }

        $this->logger->info('Decided a head from its CI.', ['project' => $project, 'change' => $change->id->value, 'head' => $change->head->hash, 'admission' => $admission->value]);

        return new HeadDecision($change, $admission, $this->readAgainAtFor($admission));
    }

    public function readAgainAt(): DateTimeImmutable
    {
        return $this->clock->now()->modify('+'.self::READ_AGAIN_AFTER_SECONDS.' seconds');
    }

    // As the lane judges it, because a head whose CI the lane requested again after its blocker merged would otherwise read red, or green on the old runs, until its fresh CI finished; the read-again schedule of a pending head keeps it read meanwhile.
    /**
     * @throws Exception
     */
    private function judged(string $project, OpenChange $change, CiState $ci): CiState
    {
        $freshAfter = $this->lane->freshCiAfter($project, $change->id, $change->head);

        return $freshAfter instanceof DateTimeImmutable ? $ci->startedAfter($freshAfter) : $ci;
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function isStillTheHeadOf(string $project, OpenChange $change): bool
    {
        return $this->changes->isHeadOf($project, $change->id, $change->head);
    }

    // Red too, because a CI rerun can turn the same head green without a new head or a new listing (#4780).
    private function readAgainAtFor(HeadAdmission $admission): ?DateTimeImmutable
    {
        return in_array($admission, [HeadAdmission::Pending, HeadAdmission::Red, HeadAdmission::CiCancelled], true) ? $this->readAgainAt() : null;
    }
}
