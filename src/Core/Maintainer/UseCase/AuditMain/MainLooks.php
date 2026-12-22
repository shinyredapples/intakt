<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\AuditMain;

use Intakt\Core\Maintainer\Contract\MaintainerServices;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class MainLooks
{
    // Ten ticks, because one look lists main and its runs and reads the log of each failed job, from the installation's hour the heads also need, and an audit that could not run needs a wait before it is tried again.
    public const int SECONDS = 600;

    public function __construct(
        #[Autowire(service: MaintainerServices::MAIN_AUDIT_LOOKS)]
        private CacheItemPoolInterface $pool,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    // Taken before the look, so a look that fails is not repeated on every tick either.
    public function isDue(string $project): bool
    {
        $item = $this->pool->getItem('main-audit-look-'.hash('sha256', $project));
        $now = $this->clock->now()->getTimestamp();
        $due = $item->get();

        if ($item->isHit() && is_int($due) && $now < $due) {
            return false;
        }

        // Skipped when the time cannot be saved, because a pool that refuses every write would otherwise admit a look on every tick.
        if (!$this->pool->save($item->set($now + self::SECONDS)->expiresAfter(self::SECONDS))) {
            $this->logger->warning('The CI of the main branch of {project} is not checked for a failed audit in this tick, because the time of the next look could not be saved.', ['project' => $project]);

            return false;
        }

        return true;
    }
}
