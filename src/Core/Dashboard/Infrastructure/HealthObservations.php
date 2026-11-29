<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\DashboardServices;
use Intakt\Core\Dashboard\Domain\Health;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The broken count of the last reading, so the Projects page shows its sub-tab badge without waiting on the admin API or a forge check; the scheduler's push reads the pieces at least once a minute.
final readonly class HealthObservations
{
    private const string KEY = 'health-broken';

    public function __construct(
        #[Autowire(service: DashboardServices::HEALTH_PUSHES)]
        private CacheItemPoolInterface $kept,
    ) {
    }

    public function observed(Health $health): Health
    {
        $this->kept->save($this->kept->getItem(self::KEY)->set($health->brokenCount()));

        return $health;
    }

    // Zero before the first reading, because no piece is known to be broken then.
    public function lastBrokenCount(): int
    {
        $count = $this->kept->getItem(self::KEY)->get();

        return is_int($count) ? $count : 0;
    }
}
