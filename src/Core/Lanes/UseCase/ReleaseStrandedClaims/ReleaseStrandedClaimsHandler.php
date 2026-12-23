<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\ClaimedBuilds;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\HeldClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

// A slot whose build no worker runs and no queue holds would otherwise stay held for good, because only a build's own end releases it.
#[AsCommandHandler(handles: ReleaseStrandedClaims::class)]
final readonly class ReleaseStrandedClaimsHandler
{
    // Far longer than a live fill needs between its claim's commit and the send of the build.
    public const string GRACE = '5 minutes';

    public const string NOT_BUILT = 'its build never started, or its worker is gone';

    public const string NOT_RELEASED = 'its build ended, but its slot was not given back';

    public function __construct(
        private CurrentBuildClaims $claims,
        private ClaimMessagesInQueue $messages,
        private ClaimedBuilds $builds,
        private HeldClaims $standings,
        private MessageBusInterface $commands,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): void
    {
        $claimedBy = $this->clock->now()->modify('-'.self::GRACE);

        foreach ($this->claims->held() as $claim) {
            if ($claim->claimedAt <= $claimedBy) {
                $this->check($claim);
            }
        }
    }

    private function check(SlotClaim $claim): void
    {
        try {
            $this->releaseIfStranded($claim);
        }
        // Boundary: one claim's check, whatever it threw, because the other slots must still be checked; the next check tries this one again.
        catch (Throwable $failure) {
            $this->logger->error('Could not check whether the claim of issue {issue} of project "{project}" in slot {slot} is stranded: {reason}', [...$this->contextOf($claim), 'reason' => $failure->getMessage(), 'exception' => $failure]);
        }
    }

    // Decided under the build's lock, so no build starts or ends and no second check decides between what is read here and the release.
    private function releaseIfStranded(SlotClaim $claim): void
    {
        $this->builds->unlessBuilding($claim, fn () => $this->releaseIfNothingElseWill($claim));
    }

    // The queue before the slot, because a release leaves the queue only after it freed the slot.
    private function releaseIfNothingElseWill(SlotClaim $claim): void
    {
        if ($this->messages->holdOneOf($claim) || !$this->isStillHeld($claim)) {
            return;
        }

        if ($this->builds->hasEnded($claim)) {
            $this->release($claim, self::NOT_RELEASED);

            return;
        }

        // Only a task the work source still lists as new work, because a claimed rework (#4688) and a task no longer eligible (#4689) keep their slot for now; a short listing is asked again at the next check.
        if ($this->standings->standingOf($claim) instanceof DateTimeImmutable) {
            $this->builds->endWith($claim, fn () => $this->release($claim, self::NOT_BUILT));
        }
    }

    // By value, because each listing builds its own objects.
    private function isStillHeld(SlotClaim $claim): bool
    {
        return array_any($this->claims->held(), static fn (SlotClaim $held): bool => [$held->project, $held->task, $held->slot, $held->claimedAt->format('Uu')] === [$claim->project, $claim->task, $claim->slot, $claim->claimedAt->format('Uu')]);
    }

    private function release(SlotClaim $claim, string $reason): void
    {
        $this->commands->dispatch(new ReleaseBuildSlot($claim->project, $claim->slot, $claim->task, $reason, BuildEnd::NotStarted, $claim->claimedAt));
        $this->logger->warning('Slot {slot} was held by issue {issue} of project "{project}" with no build running or queued, so its release is queued: {reason}', [...$this->contextOf($claim), 'reason' => $reason]);
    }

    /**
     * @return array<string, int|string>
     */
    private function contextOf(SlotClaim $claim): array
    {
        return ['project' => $claim->project, 'issue' => $claim->task, 'slot' => $claim->slot];
    }
}
