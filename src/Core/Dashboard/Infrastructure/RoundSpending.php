<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\RoundCosts;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;

// The tokens and cost of many rounds from the usage rows read one page at a time, because they are most of a busy ledger and a project card sums every round its project ran (#5270). A call is counted once its ending row is read, priced and counted by the same rules as a whole read, with its start row held until then, because the vendor appends a call's start before its ending and only the start names the round; a call still open after the last page is priced as one without an ending.
final readonly class RoundSpending
{
    // Five hundred, because a page and the calls still open then stay far below the memory limit, while a ledger of fifty thousand events takes only a hundred queries.
    private const int PAGE = 500;

    // Only these end a call, because the vendor's UsageLedger writes a call's start as started and its end as one of them.
    private const array ENDINGS = ['settled', 'unsettled'];

    public function __construct(
        private Ledger $ledger,
        private RoundCosts $costs,
        private RoundPayloads $payloads,
    ) {
    }

    /**
     * @param list<string> $rounds
     *
     * @return array<string, array{TokenFigures, Cost}>
     */
    public function of(array $rounds): array
    {
        $asked = array_fill_keys($rounds, true);
        $spent = [];
        $open = [];
        $after = null;

        do {
            $page = iterator_to_array($this->ledger->readOfKindAfter(LedgerEventKind::UsageRecorded, $after, self::PAGE), false);
            [$open, $ended] = $this->sorted($page, $asked, $open);
            $spent = $this->added($spent, $ended);
            $after = array_last($page)?->id;
        } while (self::PAGE === count($page));

        return $this->added($spent, array_merge([], ...array_values($open)));
    }

    // Kept in the ledger's order with its start row, because the costs and tokens are counted by the rules of a whole read, which pair a call's ending with the start before it.
    /**
     * @param list<RecordedEvent>                $page
     * @param array<string, true>                $asked
     * @param array<string, list<RecordedEvent>> $open
     *
     * @return array{array<string, list<RecordedEvent>>, list<RecordedEvent>}
     */
    private function sorted(array $page, array $asked, array $open): array
    {
        $ended = [];

        foreach ($page as $row) {
            $names = $this->namesOf($row);
            $call = $names[2];

            if (null === $call) {
                continue;
            }

            if ($this->startsAnAskedCall($names, $asked)) {
                $open[$call][] = $row;

                continue;
            }

            if ($this->endsAnOpenCall($names, $open)) {
                array_push($ended, ...$open[$call]);
                $ended[] = $row;
                unset($open[$call]);
            }
        }

        return [$open, $ended];
    }

    // Decoded as plain JSON for the three names alone, because turning every other round's row into its payload class cost more than the counting it spares, as in BoardCardRows; a kept row is still read through RoundPayloads, which skips one that does not deserialize.
    /**
     * @return array{?string, ?string, ?string}
     */
    private function namesOf(RecordedEvent $row): array
    {
        $payload = json_decode($row->event->payload, true);

        if (!is_array($payload)) {
            return [null, null, null];
        }

        $text = static fn (string $name): ?string => is_string($payload[$name] ?? null) ? $payload[$name] : null;

        return [$text('phase'), $text('round'), $text('call')];
    }

    /**
     * @param array{?string, ?string, ?string} $names
     * @param array<string, true>              $asked
     */
    private function startsAnAskedCall(array $names, array $asked): bool
    {
        [$phase, $round] = $names;

        return 'started' === $phase && null !== $round && isset($asked[$round]);
    }

    /**
     * @param array{?string, ?string, ?string}   $names
     * @param array<string, list<RecordedEvent>> $open
     */
    private function endsAnOpenCall(array $names, array $open): bool
    {
        [$phase, , $call] = $names;

        return null !== $call && isset($open[$call]) && in_array($phase, self::ENDINGS, true);
    }

    /**
     * @param array<string, array{TokenFigures, Cost}> $spent
     * @param list<RecordedEvent>                      $rows
     *
     * @return array<string, array{TokenFigures, Cost}>
     */
    private function added(array $spent, array $rows): array
    {
        $tokens = new LedgerTokens();
        $rounds = [];

        foreach ($rows as $row) {
            $usage = $this->payloads->usageOf($row);

            if (null !== $usage) {
                $tokens->add($usage);
            }

            if ($usage instanceof UsageStarted && null !== $usage->round) {
                $rounds[$usage->round] = true;
            }
        }

        $rounds = array_map(strval(...), array_keys($rounds));
        $costs = $this->costs->costsIn(new RecordedEvents($rows), ...$rounds);

        foreach ($rounds as $round) {
            [$tokensSoFar, $costSoFar] = $spent[$round] ?? [TokenFigures::none(), Cost::none()];
            $spent[$round] = [$tokensSoFar->plus($tokens->ofRound($round)), $costSoFar->plus($costs->of($round))];
        }

        return $spent;
    }
}
