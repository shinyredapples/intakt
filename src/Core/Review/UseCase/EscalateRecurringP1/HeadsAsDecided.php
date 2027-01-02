<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Contract\VerdictStepDone;

// The head each round's decision was made on. A head with a kept decision counts as the head before the merge, because merging main in fixes nothing and nobody judged it anew.
final readonly class HeadsAsDecided
{
    /**
     * @param array<string, ?string> $before
     */
    private function __construct(
        private array $before,
    ) {
    }

    // By head and not by round, because a second look at a merged head shows no newer head either.
    /**
     * @param array<string, ?string>                      $heads
     * @param list<VerdictStepDone|RecurringP1HandedOver> $events
     *
     * @return array<string, ?string>
     */
    public static function of(array $heads, array $events): array
    {
        $before = [];

        foreach ($events as $event) {
            $kept = $event instanceof VerdictStepDone ? $event->keptFrom : null;
            $merged = $heads[$event->round] ?? null;

            if (null !== $kept && null !== $merged) {
                $before[$merged] = $heads[$kept] ?? null;
            }
        }

        return array_map(new self($before)->firstOf(...), $heads);
    }

    // Through every clean merge in a row. Null when that head cannot be read, because nothing then shows that the merged one is newer.
    private function firstOf(?string $head): ?string
    {
        while (null !== $head && array_key_exists($head, $this->before)) {
            $head = $this->before[$head];
        }

        return $head;
    }
}
