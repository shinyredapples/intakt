<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Which open heads' owner decisions the pass reads from the forge. A comment or a review moves the pull request's update time, so a head whose listed time was already read costs no request until it moves, and the installation's hour stays for the calls the loop cannot do without.
final readonly class OwnerDecisionReads
{
    // Ten ticks, so a decision the update time did not show (a push GitHub recorded late, say) is still read soon.
    public const int SETTLED_SECONDS = 600;
    // Because an update time holds whole seconds and the listing is older than the read, a second decision can share the time already listed; after this long no new one can.
    public const int QUIET_SECONDS = 120;

    public function __construct(
        #[Autowire(service: WatcherServices::OWNER_DECISION_READS)]
        private CacheItemPoolInterface $settled,
        private ClockInterface $clock,
    ) {
    }

    // With the earlier heads read beside the listed one, or null for the listed head's own read, because a head that turns out to share a decision with more of them is due again, and one that shares none was still looked at.
    /**
     * @param ?list<ListedHead> $earlier
     */
    public function isDue(string $project, OpenChange $change, ?array $earlier = null): bool
    {
        $due = $this->settled->getItem(self::keyOf($project, $change, $earlier))->get();

        return !is_int($due) || $this->clock->now()->getTimestamp() >= $due;
    }

    // Asked before the read begins, because a decision made while the forge answers can share the listed second and be missing from the answer.
    public function isQuiet(OpenChange $change): bool
    {
        return $this->clock->now()->getTimestamp() - $change->updatedAt->getTimestamp() >= self::QUIET_SECONDS;
    }

    // Only for a read that began while the head was quiet. A pool that refuses the write only leaves the head due, because an extra request costs less than a decision nobody reads.
    /**
     * @param ?list<ListedHead> $earlier
     */
    public function settled(string $project, OpenChange $change, ?array $earlier = null): void
    {
        $this->settled->save($this->settled->getItem(self::keyOf($project, $change, $earlier))->set($this->clock->now()->getTimestamp() + self::SETTLED_SECONDS)->expiresAfter(self::SETTLED_SECONDS));
    }

    // Length-prefixed, because a project name and a change address both come from outside and a joined key could name another head.
    /**
     * @param ?list<ListedHead> $earlier
     */
    private static function keyOf(string $project, OpenChange $change, ?array $earlier): string
    {
        $read = null === $earlier ? [] : ['earlier', ...array_column($earlier, 'head')];
        $parts = array_map(static fn (string $part): string => strlen($part).':'.$part, [$project, $change->id->value, $change->head->hash, (string) $change->updatedAt->getTimestamp(), ...$read]);

        return 'watcher-owner-decision-read-'.hash('sha256', implode('', $parts));
    }
}
