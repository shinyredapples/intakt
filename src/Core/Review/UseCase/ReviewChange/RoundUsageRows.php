<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReviewChange;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\RoundUsage;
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
    public function of(string ...$roundIds): RoundUsage
    {
        $starts = $this->startsIn($roundIds);
        $calls = array_unique(array_map(static fn (UsageStarted $start): string => $start->call, array_filter($starts)));

        if ([] === $calls) {
            return new RoundUsage([], []);
        }

        $rows = [];

        foreach ($this->ledger->readOfKindsMentioning($this->quoted($calls), LedgerEventKind::UsageRecorded) as $row) {
            $id = $row->id->toRfc4122();
            $read = array_key_exists($id, $starts) ? $starts[$id] : $row;

            if (null !== $read) {
                $rows[] = $read;
            }
        }

        return RoundUsage::from($rows, $this->payloads);
    }

    /**
     * @param array<array-key, string> $roundIds
     *
     * @return array<string, UsageStarted|null>
     */
    // Keep each start by row id because the second read finds it again and two starts can share a call id.
    private function startsIn(array $roundIds): array
    {
        $asked = array_flip($roundIds);
        $starts = [];

        foreach ($this->ledger->readOfKindsMentioning($this->quoted($roundIds), LedgerEventKind::UsageRecorded) as $row) {
            $started = RoundUsage::readStart($row, $this->payloads);

            if ($started instanceof RecordedEvent) {
                continue;
            }

            $starts[$row->id->toRfc4122()] = null !== $started?->round && isset($asked[$started->round]) ? $started : null;
        }

        return $starts;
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
