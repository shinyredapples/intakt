<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use NoDiscard;

// Kept apart from the shared holds because only the owner ends a pause or a drain, so no moment given in advance may end it for them.
interface OwnerControls
{
    // A pause ends at its expiry when the owner chose one, and a second pause while one stands changes nothing, because the first one's end must not move.
    public function pause(?DateTimeImmutable $until): void;

    public function resume(): void;

    // True when this call started the drain and false when one already stood, so that a deploy ends only the drain it started.
    #[NoDiscard]
    public function drain(): bool;

    public function undrain(): void;

    // Ends the budget back-off placed before it for good, but never a failure back-off; the percent is checked because the owner types it.
    /**
     * @throws CeilingOverrideRefused
     */
    public function overrideCeiling(CeilingOverride $override): void;

    // The moment the drain standing now began, null when none stands, because the long-drain notice counts from it.
    public function drainedSince(): ?DateTimeImmutable;
}
