<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReviewChange;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;

// Only the usage rows of the asked rounds' calls, in two reads, because reading the whole kind grew with every round the install ever ran until a worker ran out of memory starting a reviewer (#5269).
final readonly class RoundUsageRows
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
    ) {
    }

    // A call's ending rows name only the call, because only its started row names the round, so the calls are found first.
    /**
     * @return list<RecordedEvent>
     */
    public function of(string ...$roundIds): array
    {
        $calls = $this->callsStartedIn($roundIds);

        return [] === $calls ? [] : iterator_to_array($this->ledger->readOfKindsMentioning($this->quoted($calls), LedgerEventKind::UsageRecorded), false);
    }

    /**
     * @param array<array-key, string> $roundIds
     *
     * @return list<string>
     */
    // The match is on the payload text, so each started row is decoded and its round checked again before its call counts.
    private function callsStartedIn(array $roundIds): array
    {
        $asked = array_flip($roundIds);
        $calls = [];

        foreach ($this->ledger->readOfKindsMentioning($this->quoted($roundIds), LedgerEventKind::UsageRecorded) as $row) {
            $started = $this->payloads->of($row, UsageStarted::class);

            if ('started' === $started?->phase && null !== $started->round && array_key_exists($started->round, $asked)) {
                $calls[] = $started->call;
            }
        }

        return array_values(array_unique($calls));
    }

    /**
     * @param array<array-key, string> $ids
     */
    // As JSON strings with their quotes, because a bare id would also match a longer id that starts with it.
    private function quoted(array $ids): Mentions
    {
        return new Mentions(...array_values(array_map(static fn (string $id): string => json_encode($id, JSON_THROW_ON_ERROR), $ids)));
    }
}
