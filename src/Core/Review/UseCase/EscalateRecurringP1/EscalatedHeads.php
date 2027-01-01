<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Review\Contract\RecurringP1Found;
use Intakt\Core\Review\Domain\ReviewRound;

// Whether a P1 that came back on a round's head went to the escalation and not to the Maintainer. Also once the escalation is answered, because its answer is read by that head alone and a merged head would pass without it.
final readonly class EscalatedHeads
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private StandingHandOvers $handOvers,
    ) {
    }

    /**
     * @param list<ReviewRound> $ofChange
     */
    public function hold(ReviewRound $round, array $ofChange): bool
    {
        $onItsHead = array_filter($ofChange, static fn (ReviewRound $other): bool => $other->sharesHeadWith($round));

        return $this->hasARecurringP1(array_values(array_map(static fn (ReviewRound $other): string => $other->id()->toRfc4122(), $onItsHead)))
            && !$this->handOvers->coverHeadOf($round, $ofChange);
    }

    // By its own round, because another line can name one of these rounds as the first that flagged the key.
    /**
     * @param list<string> $rounds
     */
    private function hasARecurringP1(array $rounds): bool
    {
        foreach ($this->ledger->readOfKindsMentioning(new Mentions(...$rounds), LedgerEventKind::RecurringP1Found) as $recorded) {
            $found = $this->payloads->of($recorded, RecurringP1Found::class);

            if ($found instanceof RecurringP1Found && in_array($found->round, $rounds, true)) {
                return true;
            }
        }

        return false;
    }
}
