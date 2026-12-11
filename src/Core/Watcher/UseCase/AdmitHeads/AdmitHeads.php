<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\AdmitHeads;

use DateTimeImmutable;
use Intakt\Core\Watcher\Domain\AdmissionDecision;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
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
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function __invoke(string $project, OpenChange $change): HeadDecision
    {
        $ci = $this->forge->ciStateOf($project, $change->head);

        if (!$ci->head->equals($change->head)) {
            throw new ForgeReadFailed('The forge answered the CI state of another head.');
        }

        $admission = $this->decision->admissionOf($ci);

        // A push between the listing and the CI read cancels the listed head's run and starts its replacement on the new head, out of this read's sight, so the cancellation decides only a head that is still the pull request's.
        if (HeadAdmission::CiCancelled === $admission && !$this->isStillTheHeadOf($project, $change)) {
            $admission = HeadAdmission::Pending;
            $this->logger->info('A cancelled head moved on since the listing, so it waits for the next listing.', ['project' => $project, 'change' => $change->id->value, 'head' => $change->head->hash]);
        }

        $this->logger->info('Decided a head from its CI.', ['project' => $project, 'change' => $change->id->value, 'head' => $change->head->hash, 'admission' => $admission->value]);

        return new HeadDecision($change, $admission, $this->readAgainAtFor($admission));
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function isStillTheHeadOf(string $project, OpenChange $change): bool
    {
        return $this->changes->isHeadOf($project, $change->id, $change->head);
    }

    // Red and cancelled CI too, because a CI rerun can turn the same head green without a new head or a new listing (#4780).
    private function readAgainAtFor(HeadAdmission $admission): ?DateTimeImmutable
    {
        return in_array($admission, [HeadAdmission::Pending, HeadAdmission::Red, HeadAdmission::CiCancelled], true) ? $this->readAgainAt() : null;
    }

    private function readAgainAt(): DateTimeImmutable
    {
        return $this->clock->now()->modify('+'.self::READ_AGAIN_AFTER_SECONDS.' seconds');
    }
}
