<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Override;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

// A cache that refuses saves without throwing, as a full disk does, while it reads what it holds.
final class RefusingPool extends ArrayAdapter
{
    public bool $refuses = true;

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        return !$this->refuses && parent::save($item);
    }
}
