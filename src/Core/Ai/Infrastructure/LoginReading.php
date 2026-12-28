<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What one decision read of one usable login. Whether it starts, its wait and its place in the recorded pick are decided only here and at one moment, so no two of them can differ.
#[Exclude]
final readonly class LoginReading
{
    public function __construct(
        public Account $account,
        private ?LeftOutAccount $left,
        public ?DateTimeImmutable $freeAt,
        private bool $isRejected,
        private bool $isExcluded,
    ) {
    }

    // Never the account the call may not use, never a key seen rejected, and never an account at a ceiling, because only a ranking can say that one is free again; an ended cooldown or hold frees the account, because its end is all that held it.
    public function isOpen(DateTimeImmutable $now): bool
    {
        return !$this->isExcluded && !$this->isRejected && LeftOutCause::CoolingDown === ($this->left->cause ?? LeftOutCause::CoolingDown) && 0 === $this->secondsHeld($now);
    }

    // Null for the account the call may not use and for a key seen rejected that nothing holds into the future, because no wait brings either back to this call. However far a reset is, because a shorter wait would only be refused again.
    public function secondsToWait(DateTimeImmutable $now): ?int
    {
        $seconds = $this->secondsHeld($now);

        return $this->isExcluded || ($this->isRejected && 0 === $seconds) ? null : $seconds;
    }

    public function secondsCooling(DateTimeImmutable $now): int
    {
        return $this->secondsTo($this->freeAt, $now);
    }

    // A running cooldown is added by CoolingAccounts. A key seen rejected that nothing holds into the future names no reset, because a time that has passed would stand in the ledger as the earliest reset and end no wait. The account the call may not use has an entry only while something holds it, because the ledger must not name a cause that is not there.
    public function leftOutBesideACooldown(DateTimeImmutable $now): ?LeftOutAccount
    {
        if ($this->isOpen($now) || ($this->isExcluded && 0 === $this->secondsHeld($now))) {
            return null;
        }
        if ($this->isRejected && 0 === $this->secondsHeld($now)) {
            return new LeftOutAccount($this->account, $this->left->cause ?? LeftOutCause::CoolingDown, null);
        }

        // Without the entry that names no running end, because its cooldown is all a rejected key waits for and the ledger names the end of the wait.
        return $this->isRejected && 0 === $this->secondsToReset($now) ? null : $this->left;
    }

    // A Budget hold's end too, because the cooldown read does not know it.
    private function secondsHeld(DateTimeImmutable $now): int
    {
        return max($this->secondsCooling($now), $this->secondsToReset($now));
    }

    // The longest cooldown for an unknown reset, because no shorter one is known to be enough; none for a key seen rejected, because only an end that is known can bring it back.
    private function secondsToReset(DateTimeImmutable $now): int
    {
        if ($this->left instanceof LeftOutAccount && !$this->left->resetsAt instanceof DateTimeImmutable) {
            return $this->isRejected ? 0 : AccountCooldowns::LONGEST_SECONDS;
        }

        return $this->secondsTo($this->left?->resetsAt, $now);
    }

    // Rounded up, because a wait that ends a fraction of a second before the end is refused once more.
    private function secondsTo(?DateTimeImmutable $end, DateTimeImmutable $now): int
    {
        if (!$end instanceof DateTimeImmutable) {
            return 0;
        }

        return max(0, $end->getTimestamp() - $now->getTimestamp() + ($end->format('u') > $now->format('u') ? 1 : 0));
    }
}
