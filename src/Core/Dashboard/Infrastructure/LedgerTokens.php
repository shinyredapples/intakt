<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Generator;
use Intakt\Core\Review\Contract\RoundCostList;
use Intakt\Core\Review\Contract\RoundCosts;
use Intakt\Core\Review\Contract\RoundUsage;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageSettled;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageUnsettled;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Only the started row names the round, so the settled or unsettled row that carries the tokens is tied to it by its call id, wherever it sits in the ledger; excluded from the container because LedgerRounds builds one per read.
#[Exclude]
final class LedgerTokens
{
    /** @var array<string, string> */
    private array $roundOfCall = [];

    /** @var array<string, TokenFigures> */
    private array $usedByCall = [];

    /** @var array<string, TokenFigures>|null */
    private ?array $totals = null;

    public function add(UsageStarted|UsageSettled|UsageUnsettled $usage): void
    {
        $this->totals = null;
        if ($usage instanceof UsageStarted) {
            $this->tieToRound($usage);

            return;
        }

        $this->countUsages($usage);
    }

    // Count as the rows are priced because retaining all the decoded endings would grow with the ledger.
    public function priced(RoundUsage $usage, RoundCosts $costs, string ...$rounds): RoundCostList
    {
        $starts = $this->counting($usage->starts);
        $endings = $this->counting($usage->endings);
        $prices = $costs->costsIn(new RoundUsage($starts, $endings), ...$rounds);

        // Finish both counts because a fixed price need not read any rows.
        foreach ([$starts, $endings] as $rows) {
            while ($rows->valid()) {
                $rows->next();
            }
        }

        return $prices;
    }

    public function ofRound(string $round): TokenFigures
    {
        $this->totals ??= $this->byRound();

        return $this->totals[$round] ?? TokenFigures::none();
    }

    // The ids come from the values' keys turned back into text, because PHP turns a key of digits into an integer.
    /**
     * @param list<string> $rounds
     *
     * @return list<string>
     */
    public function callsOf(array $rounds): array
    {
        return array_map(strval(...), array_keys(array_filter($this->roundOfCall, static fn (string $round): bool => in_array($round, $rounds, true))));
    }

    private function tieToRound(UsageStarted $started): void
    {
        if (null !== $started->round) {
            $this->roundOfCall[$started->call] = $started->round;
        }
    }

    private function countUsages(UsageSettled|UsageUnsettled $ended): void
    {
        foreach ($ended->usages as $row) {
            $this->usedByCall[$ended->call] = ($this->usedByCall[$ended->call] ?? TokenFigures::none())->plus($row->figures());
        }
    }

    // Sum once after all starts and endings because a start can arrive after its ending.
    /**
     * @return array<string, TokenFigures>
     */
    private function byRound(): array
    {
        $totals = [];
        foreach ($this->usedByCall as $call => $used) {
            $round = $this->roundOfCall[$call] ?? null;
            if (null !== $round) {
                $totals[$round] = ($totals[$round] ?? TokenFigures::none())->plus($used);
            }
        }

        return $totals;
    }

    /**
     * @template T of UsageStarted|UsageSettled|UsageUnsettled
     *
     * @param iterable<T> $rows
     *
     * @return Generator<int, T>
     */
    private function counting(iterable $rows): Generator
    {
        foreach ($rows as $row) {
            $this->add($row);

            yield $row;
        }
    }
}
