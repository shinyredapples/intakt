<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Override;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

// A cache pool that starts refusing the saves or deletions of the keys a test names, without throwing, so a write the cache refuses after an earlier one it accepted can be forced.
final class PoolRefusingWrites extends ArrayAdapter
{
    /**
     * @var list<string>
     */
    private array $refusedSaves = [];

    /**
     * @var list<string>
     */
    private array $refusedDeletions = [];

    public function refuseSavesOf(string $keyPart): void
    {
        $this->refusedSaves[] = $keyPart;
    }

    public function refuseDeletionsOf(string $keyPart): void
    {
        $this->refusedDeletions[] = $keyPart;
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        return !self::isNamed($item->getKey(), $this->refusedSaves) && parent::save($item);
    }

    #[Override]
    public function deleteItem(mixed $key): bool
    {
        return !self::isNamed((string) $key, $this->refusedDeletions) && parent::deleteItem($key);
    }

    /**
     * @param list<string> $keyParts
     */
    private static function isNamed(string $key, array $keyParts): bool
    {
        return array_any($keyParts, static fn (string $part): bool => str_contains($key, $part));
    }
}
