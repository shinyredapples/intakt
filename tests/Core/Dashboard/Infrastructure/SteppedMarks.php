<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Closure;
use Override;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

// Runs a step at the two moments between which the publisher does not hold its lock, so a test can let another worker publish there, and can refuse to save or delete a mark.
final class SteppedMarks extends ArrayAdapter
{
    /** @var (Closure(): void)|null */
    public ?Closure $afterNextLook = null;

    /** @var (Closure(): void)|null */
    public ?Closure $beforeNextDelete = null;

    public bool $deletes = true;

    public bool $saves = true;

    public int $looks = 0;

    #[Override]
    public function hasItem(mixed $key): bool
    {
        // Capped, so a publisher that never stops looking fails its test instead of hanging it.
        $marked = ++$this->looks < 50 && parent::hasItem($key);
        $step = $this->afterNextLook;
        $this->afterNextLook = null;
        $step?->__invoke();

        return $marked;
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->saves && parent::save($item);
    }

    #[Override]
    public function deleteItem(mixed $key): bool
    {
        $step = $this->beforeNextDelete;
        $this->beforeNextDelete = null;
        $step?->__invoke();

        return $this->deletes && parent::deleteItem($key);
    }
}
