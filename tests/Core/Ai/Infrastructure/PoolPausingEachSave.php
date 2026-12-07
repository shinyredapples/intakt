<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Fiber;
use Override;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

// Suspends the fiber that saves before each save, so a test can run a read while a writer's save has not returned yet; outside a fiber it saves at once.
final class PoolPausingEachSave extends ArrayAdapter
{
    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        if (Fiber::getCurrent() instanceof Fiber) {
            Fiber::suspend();
        }

        return parent::save($item);
    }
}
