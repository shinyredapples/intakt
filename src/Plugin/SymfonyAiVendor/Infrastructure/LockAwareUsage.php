<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use Closure;
use Doctrine\DBAL\Exception\RetryableException;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Plugin\Vendor\Contract\LockedBeforeTheCall;
use Intakt\Plugin\Vendor\Contract\UsageNotRecorded;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

// Apart from SymfonyAiVendor, because whether a lock came before any model was asked changes with what may be paid for twice, not with how a review runs; excluded from the container because the vendor creates it with new.
#[Exclude]
final readonly class LockAwareUsage
{
    public function __construct(private UsageLedger $usage)
    {
    }

    /**
     * @template T
     *
     * @param Closure(): T $step
     *
     * @return T
     *
     * @throws LockedBeforeTheCall
     */
    public function beforeAnyCall(Closure $step): mixed
    {
        try {
            return $step();
        } catch (RetryableException $lock) {
            throw new LockedBeforeTheCall($lock);
        }
    }

    public function reserve(string $project, AnsweringTier $tier, ReviewerConversation $conversation): UsageReservation
    {
        try {
            return $this->usage->reserveForReviewer($project, $tier, $conversation);
        } catch (UsageNotRecorded $refused) {
            throw $this->toldApart($refused);
        }
    }

    // A reviewer that lists no tools asks no model, so a lock on its row is still one before the call.
    public function settle(TierRoutedPlatform $platform, UsageReservation $reservation): void
    {
        if ($platform->wasAsked()) {
            $this->usage->settle($reservation, ...$platform->rounds());

            return;
        }

        $this->settleUnasked($reservation);
    }

    public function settleUnasked(UsageReservation $reservation): void
    {
        try {
            $this->usage->settle($reservation);
        } catch (UsageNotRecorded $refused) {
            throw $this->toldApart($refused);
        }
    }

    // Left unsettled, never settled as well, so the call's usage is counted once, also for a cut stream; a lock before the platform was asked has none to count.
    public function unanswered(TierRoutedPlatform $platform, UsageReservation $reservation, Throwable $failure): Throwable
    {
        if ($failure instanceof RetryableException && !$platform->wasAsked()) {
            return $this->lockedOut($reservation, $failure);
        }

        $this->usage->leaveUnsettled($reservation, $failure, ...$platform->rounds());

        return TypedProviderFailure::of($failure);
    }

    // Settled with no usage, because no model was asked; a lock on that row too must not hide this one, and the ledger has logged the row.
    public function lockedOut(UsageReservation $reservation, RetryableException $lock): LockedBeforeTheCall
    {
        try {
            $this->usage->settle($reservation);
        } catch (UsageNotRecorded) {
            // Ignored, because the review starts again either way and the new try reserves its own row.
        }

        return new LockedBeforeTheCall($lock);
    }

    // The first try may have asked a model, so a lock before the second try's own call must not start the whole review again and pay for the first one twice.
    /**
     * @param Closure(): Verdict $retry
     */
    public function afterTheFirstTry(Closure $retry): Verdict
    {
        try {
            return $retry();
        } catch (LockedBeforeTheCall $locked) {
            throw $locked->lock;
        }
    }

    // A lock on the usage ledger is a lock like any other, so only for a row no model was asked before.
    private function toldApart(UsageNotRecorded $refused): LockedBeforeTheCall|UsageNotRecorded
    {
        return $refused->wasLockedOut() ? new LockedBeforeTheCall($refused) : $refused;
    }
}
