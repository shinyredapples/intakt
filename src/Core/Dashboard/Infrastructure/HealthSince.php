<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Intakt\Core\Dashboard\Contract\DashboardServices;
use Intakt\Core\Dashboard\Domain\HealthPiece;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

// The first moment a piece was seen failing, because no source keeps when a piece broke; a piece that works again forgets it, so the next failure starts a new clock.
final readonly class HealthSince
{
    private const string LOCK = 'dashboard.health-since.';

    public function __construct(
        #[Autowire(service: DashboardServices::HEALTH_SINCE)]
        private CacheItemPoolInterface $seen,
        private ClockInterface $clock,
        private LockFactory $locks,
    ) {
    }

    // Every write is made under the piece's lock after a read under it, so a worker that missed the record never overwrites the first failure another worker kept; a worker that finds the lock held shows no time rather than wait.
    public function of(HealthPiece $piece): HealthPiece
    {
        $key = hash('xxh128', $piece->name);
        $kept = $this->kept($key);

        if ($piece->isBroken() && $kept instanceof DateTimeImmutable) {
            return $piece->since($kept);
        }

        if (!$piece->isBroken() && !$kept instanceof DateTimeImmutable) {
            return $piece;
        }

        $lock = $this->locks->createLock(self::LOCK.$key);
        if (!$lock->acquire(false)) {
            return $piece;
        }

        try {
            return $piece->isBroken() ? $piece->since($this->kept($key) ?? $this->recorded($key)) : $this->forgotten($piece, $key);
        } finally {
            $lock->release();
        }
    }

    private function kept(string $key): ?DateTimeImmutable
    {
        $item = $this->seen->getItem($key);
        $kept = $item->get();
        $since = $item->isHit() && is_string($kept) ? DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $kept, new DateTimeZone('UTC')) : false;

        return false === $since ? null : $since;
    }

    private function recorded(string $key): DateTimeImmutable
    {
        $since = $this->clock->now();
        $this->seen->save($this->seen->getItem($key)->set($since->format(DateTimeInterface::ATOM)));

        return $since;
    }

    private function forgotten(HealthPiece $piece, string $key): HealthPiece
    {
        $this->seen->deleteItem($key);

        return $piece;
    }
}
