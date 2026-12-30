<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Watcher\Contract\ListedHead;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// When the watcher tries again to read a head whose decisions could not be read. A reading can take 30 seconds of tag lookups, and an update with more packages than fit into them, or a package whose repository cannot be read, fails every time, so without the wait each pass would hold up every other pull request.
final readonly class UnreadHeads
{
    // Ten ticks, because the wait only delays a question the request at the end covers too.
    public const int SECONDS = 600;

    public function __construct(
        #[Autowire(service: ReviewServices::UNREAD_HEADS)]
        private CacheItemPoolInterface $pool,
        private ClockInterface $clock,
    ) {
    }

    public function isDue(ListedHead $listed): bool
    {
        $due = $this->pool->getItem(self::keyOf($listed))->get();

        return !is_int($due) || $this->clock->now()->getTimestamp() >= $due;
    }

    // Set after the reading, so a slow one does not use up its own wait. A pool that refuses the write only leaves the head due, because a repeated reading costs less than a question nobody asks.
    public function wait(ListedHead $listed): void
    {
        $this->pool->save($this->pool->getItem(self::keyOf($listed))->set($this->clock->now()->getTimestamp() + self::SECONDS)->expiresAfter(self::SECONDS));
    }

    // Encoded as a list, so no project or change name can end where another begins.
    private static function keyOf(ListedHead $listed): string
    {
        return 'review-unread-head-'.hash('sha256', json_encode([$listed->project, $listed->change, $listed->head], JSON_THROW_ON_ERROR));
    }
}
