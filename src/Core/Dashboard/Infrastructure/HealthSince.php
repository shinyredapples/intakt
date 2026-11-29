<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Dashboard\Contract\DashboardServices;
use Intakt\Core\Dashboard\Domain\HealthPiece;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

// The first moment a piece was seen failing, because no source keeps when a piece broke; a piece that works again outdates it, so the next failure starts a new clock.
final readonly class HealthSince
{
    private const string LOCK = 'dashboard.health-since.';
    private const string WORKED = 'worked-';
    // To the microsecond, because a recovery and a failure seen within one second must still be told apart.
    private const string FORMAT = 'Y-m-d\TH:i:s.uP';

    public function __construct(
        #[Autowire(service: DashboardServices::HEALTH_SINCE)]
        private CacheItemPoolInterface $seen,
        private ClockInterface $clock,
        private LockFactory $locks,
    ) {
    }

    // Every first failure is written under the piece's lock after a read under it, so a worker that missed the record never overwrites the first failure another worker kept; a worker that finds the lock held shows no time rather than wait.
    public function of(HealthPiece $piece): HealthPiece
    {
        $key = hash('xxh128', $piece->name);

        if (!$piece->isBroken()) {
            return $this->worked($piece, $key);
        }

        $kept = $this->current($key);
        if ($kept instanceof DateTimeImmutable) {
            return $piece->since($kept);
        }

        $lock = $this->locks->createLock(self::LOCK.$key);
        if (!$lock->acquire(false)) {
            return $piece;
        }

        try {
            return $piece->since($this->current($key) ?? $this->recorded($key));
        } finally {
            $lock->release();
        }
    }

    // Written on every working reading and without the lock, because a first failure still being written cannot be deleted yet; the newer moment outdates it instead.
    private function worked(HealthPiece $piece, string $key): HealthPiece
    {
        $this->seen->save($this->seen->getItem(self::WORKED.$key)->set($this->clock->now()->format(self::FORMAT)));

        return $piece;
    }

    // Compared with the last working moment, because a failure kept before it belongs to an earlier outage, also when its write landed after the recovery was seen.
    private function current(string $key): ?DateTimeImmutable
    {
        $kept = $this->moment($key);
        $worked = $this->moment(self::WORKED.$key);

        return $kept instanceof DateTimeImmutable && (!$worked instanceof DateTimeImmutable || $worked < $kept) ? $kept : null;
    }

    private function moment(string $key): ?DateTimeImmutable
    {
        $item = $this->seen->getItem($key);
        $kept = $item->get();
        $at = $item->isHit() && is_string($kept) ? DateTimeImmutable::createFromFormat(self::FORMAT, $kept, new DateTimeZone('UTC')) : false;

        return false === $at ? null : $at;
    }

    private function recorded(string $key): DateTimeImmutable
    {
        $since = $this->clock->now();
        $this->seen->save($this->seen->getItem($key)->set($since->format(self::FORMAT)));

        return $since;
    }
}
