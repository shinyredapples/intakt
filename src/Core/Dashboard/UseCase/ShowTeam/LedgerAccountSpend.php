<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowTeam;

use DateTimeZone;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Budget\Contract\Prices;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenUsageRow;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageSettled;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageUnsettled;
use Symfony\Component\Clock\ClockInterface;

// The paid spend of today and of this week (from Monday), both in UTC, per API-key account, priced by the model the call's tier resolved to, as a round's cost is; a subscription bills no use, so its rows are left out.
final readonly class LedgerAccountSpend
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private Prices $prices,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, PaidSpend>
     */
    public function byAccount(): array
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $startOfToday = $now->setTime(0, 0);
        $startOfWeek = $now->modify('monday this week')->setTime(0, 0);
        $recorded = iterator_to_array($this->ledger->readOfKind(LedgerEventKind::UsageRecorded), false);
        $models = $this->modelsByCall($recorded);
        $thisWeek = array_filter($recorded, static fn (RecordedEvent $row): bool => $row->recordedAt >= $startOfWeek);
        $week = $this->costsByAccount($thisWeek, $models);
        $today = $this->costsByAccount(array_filter($thisWeek, static fn (RecordedEvent $row): bool => $row->recordedAt >= $startOfToday), $models);
        $spends = [];

        foreach ($week as $key => $cost) {
            $spends[$key] = new PaidSpend($today[$key] ?? Cost::none(), $cost);
        }

        return $spends;
    }

    /**
     * @param list<RecordedEvent> $recorded
     *
     * @return array<string, string|null>
     */
    // Every start is read, also one before this week, because a call started on Sunday may end on Monday.
    private function modelsByCall(array $recorded): array
    {
        $models = [];

        foreach ($recorded as $row) {
            $started = $this->payloads->of($row, UsageStarted::class);

            if ('started' === $started?->phase) {
                $models[$started->call] = $started->model;
            }
        }

        return $models;
    }

    /**
     * @param array<array-key, RecordedEvent> $rows
     * @param array<string, string|null>      $models
     *
     * @return array<string, Cost>
     */
    private function costsByAccount(array $rows, array $models): array
    {
        $costs = [];

        foreach ($rows as $row) {
            $this->addCostsOf($costs, $row, $models);
        }

        return $costs;
    }

    /**
     * @param array<string, Cost>        $costs
     * @param array<string, string|null> $models
     */
    // Added in place, because a copy of the whole list per usage row would grow with the week's calls.
    private function addCostsOf(array &$costs, RecordedEvent $row, array $models): void
    {
        $ended = $this->endingOf($row);

        if (null === $ended) {
            return;
        }

        foreach ($ended->usages as $usage) {
            $key = $this->paidAccountOf($usage);

            if (null !== $key) {
                $costs[$key] = ($costs[$key] ?? Cost::none())->plus($this->costOf($usage, $models[$ended->call] ?? null))->plus($this->shortfallOf($ended));
            }
        }
    }

    // Tried as settled first, because an unsettled row also reads into UsageSettled and only its phase tells the two apart.
    private function endingOf(RecordedEvent $row): UsageSettled|UsageUnsettled|null
    {
        $settled = $this->payloads->of($row, UsageSettled::class);

        if ('settled' === $settled?->phase) {
            return $settled;
        }

        $unsettled = $this->payloads->of($row, UsageUnsettled::class);

        return 'unsettled' === $unsettled?->phase ? $unsettled : null;
    }

    // Null for a row without an account or with a key of another shape, because it cannot be charged to one, and for a subscription, because it bills no use.
    private function paidAccountOf(TokenUsageRow $usage): ?string
    {
        $key = $usage->account;

        return null !== $key && false === Account::providerOfKey($key)?->spendsAPlan() ? $key : null;
    }

    // Unknown when the vendor left out the input or the output, because the other half alone would read as the whole cost.
    private function costOf(TokenUsageRow $usage, ?string $model): Cost
    {
        $cost = $this->prices->costOf($model, $usage->figures());

        return null === $usage->prompt || null === $usage->completion ? $cost->plus(Cost::unknown()) : $cost;
    }

    // Unknown for an unsettled call, because its row keeps only the rounds whose usage could be read, so their sum would read as the whole call's cost.
    private function shortfallOf(UsageSettled|UsageUnsettled $ended): Cost
    {
        return $ended instanceof UsageUnsettled ? Cost::unknown() : Cost::none();
    }
}
