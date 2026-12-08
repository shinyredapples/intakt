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

    // True when this call started the owner's drain and false when theirs already stood, so the command can tell the owner whether it changed anything; a deploy's drain does not count, because the owner's undrain does not end it.
    #[NoDiscard]
    public function drain(): bool;

    // Ends every drain, a deploy's too, because a deploy that replaced the process waiting under its drain never ends that drain itself.
    public function undrain(): void;

    // A drain of its own that also closes review admission, so the deploy ends only its own drain and no reviewer starts while it waits; it ends by itself the given number of seconds after it was placed, because the deploy may replace the process that placed it. Null while another deploy's drain stands, because two deploys at once would replace the same install.
    #[NoDiscard]
    public function drainForDeploy(int $seconds): ?DeployDrain;

    public function endDeploy(DeployDrain $drain): void;

    // Ends the budget back-off placed before it for good, but never a failure back-off; the percent is checked because the owner types it.
    /**
     * @throws CeilingOverrideRefused
     */
    public function overrideCeiling(CeilingOverride $override): void;

    // The moment the oldest drain standing now began, null when none stands, because the long-drain notice counts from it.
    public function drainedSince(): ?DateTimeImmutable;
}
