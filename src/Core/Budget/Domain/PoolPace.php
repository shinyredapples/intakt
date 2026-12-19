<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowUse;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The pace of the week read over the account pool, apart from CeilingStartGuard, because the ceilings hold an account only on its own readings while the pace reads every account's week.
#[Exclude]
final readonly class PoolPace
{
    /**
     * @param array<string, float> $ceilings
     */
    public function __construct(
        private MeasuredUse $measured,
        private CeilingOverrides $overrides,
        private ?EnabledAccounts $pool,
        private array $ceilings,
    ) {
    }

    // The other enabled accounts of every provider, each with its weekly reading and its owner's overrides; a weekly reading without a named reset gives no pace, so it is left out.
    /**
     * @return list<array{use: WindowUse, overrides: ActiveCeilingOverrides}>
     */
    public function peersOf(Account $account, DateTimeImmutable $at): array
    {
        $peers = [];
        foreach ($this->othersThan($account) as $peer) {
            $use = $this->measured->of($peer, UsageWindow::Weekly, $at);
            if ($use instanceof WindowUse && self::existedAt($use, $at) && $use->pacesAt($at)) {
                $peers[$peer->key()] = ['use' => $use, 'overrides' => $this->overrides->activeFor($peer, $at)];
            }
        }

        return array_values($peers);
    }

    // Ahead of the pool's weekly pace the short window gets the share of its ceiling the pace allows, so the week is not spent by day three; the share is the summed pace over the summed use, so an account behind its pace offsets one ahead only by the size of its gap.
    /**
     * @param array<string, float> $ceilings
     */
    public function shortCeiling(array $ceilings, DecisionReadings $readings, DateTimeImmutable $at): float
    {
        $ceiling = $ceilings[UsageWindow::FiveHour->value];
        $weeks = $this->pacedWeeksAt($readings, $ceilings[UsageWindow::Weekly->value], $at);
        $pace = array_sum(array_column($weeks, 'pace'));
        $used = array_sum(array_column($weeks, 'used'));
        if ($used <= $pace) {
            return $ceiling;
        }

        return $ceiling * $pace / $used;
    }

    /**
     * @return list<Account>
     */
    private function othersThan(Account $account): array
    {
        $enabled = array_merge(...array_map(fn (Provider $provider): array => $this->pool?->of($provider) ?? [], Provider::cases()));

        return array_values(array_filter($enabled, static fn (Account $peer): bool => $peer->key() !== $account->key()));
    }

    // Only trusted readings enter the mean, because an old reading is a lower bound on use and could pull the pool behind its pace; with none trusted the account is paced alone on its own reading, since a lower bound can show it ahead but never behind.
    /**
     * @return list<array{pace: float, used: float}>
     */
    private function pacedWeeksAt(DecisionReadings $readings, float $weeklyCeiling, DateTimeImmutable $at): array
    {
        $own = $readings->uses[UsageWindow::Weekly->value] ?? null;
        $ownWeek = $own instanceof WindowUse && self::existedAt($own, $at) ? [['use' => $own, 'ceiling' => $weeklyCeiling]] : [];
        $peerWeeks = array_map(fn (array $peer): array => ['use' => $peer['use'], 'ceiling' => $peer['overrides']->under($this->ceilings, $at)[UsageWindow::Weekly->value]], $readings->peers);
        $trusted = array_filter([...$ownWeek, ...$peerWeeks], static fn (array $week): bool => $week['use']->pacesAt($at) && $week['use']->trustedAt($at, CeilingStartGuard::TRUSTED_FOR_SECONDS));
        $weeks = [];
        foreach ([] === $trusted ? $ownWeek : $trusted as $week) {
            $pace = $this->weeklyPace($week['ceiling'], $week['use'], $at);
            if (null !== $pace) {
                $weeks[] = ['pace' => $pace, 'used' => $week['use']->usage->usedPercent];
            }
        }

        return $weeks;
    }

    // A reading taken after the decided moment is left out, because a replayed decision must see only what existed at its moment, and the trust check bounds a reading's age only from above.
    private static function existedAt(WindowUse $use, DateTimeImmutable $at): bool
    {
        return $use->takenAt <= $at;
    }

    // The pace counts the current five-hour window as already spent, so a week that just reset is not throttled by its first calls.
    private function weeklyPace(float $weeklyCeiling, WindowUse $weekly, DateTimeImmutable $at): ?float
    {
        $resetsAt = $weekly->usage->resetsAt;
        if (!$resetsAt instanceof DateTimeImmutable) {
            return null;
        }

        $week = UsageWindow::Weekly->seconds();
        $elapsed = $week - ($resetsAt->getTimestamp() - $at->getTimestamp());

        return $weeklyCeiling * min(1.0, max(0, $elapsed + UsageWindow::FiveHour->seconds()) / $week);
    }
}
