<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Override;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

// A cache pool that saves an account's window and refuses only its limit mark without throwing, because only then is a window left whose cause was never marked.
final class RefusingTheLimitMark extends ArrayAdapter
{
    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        return !str_contains($item->getKey(), '-limited-') && parent::save($item);
    }
}
