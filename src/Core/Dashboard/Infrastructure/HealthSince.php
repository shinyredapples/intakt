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

// The first moment a piece was seen failing, because no source keeps when a piece broke; a piece that works again forgets it, so the next failure starts a new clock.
final readonly class HealthSince
{
    public function __construct(
        #[Autowire(service: DashboardServices::HEALTH_SINCE)]
        private CacheItemPoolInterface $seen,
        private ClockInterface $clock,
    ) {
    }

    public function of(HealthPiece $piece): HealthPiece
    {
        $key = hash('xxh128', $piece->name);

        if (!$piece->isBroken()) {
            $this->seen->deleteItem($key);

            return $piece;
        }

        $item = $this->seen->getItem($key);
        $kept = $item->get();
        $since = $item->isHit() && is_string($kept) ? DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $kept, new DateTimeZone('UTC')) : false;

        if (false === $since) {
            $since = $this->clock->now();
            $this->seen->save($item->set($since->format(DateTimeInterface::ATOM)));
        }

        return $piece->since($since);
    }
}
