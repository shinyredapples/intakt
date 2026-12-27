<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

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

    public function isDue(string $project, OpenChange $change): bool
    {
        $due = $this->settled->getItem(self::keyOf($project, $change))->get();

        return !is_int($due) || $this->clock->now()->getTimestamp() >= $due;
    }

    // Asked before the read begins, because a decision made while the forge answers can share the listed second and be missing from the answer.
    public function isQuiet(OpenChange $change): bool
    {
        return $this->clock->now()->getTimestamp() - $change->updatedAt->getTimestamp() >= self::QUIET_SECONDS;
    }

    // Only for a read that began while the head was quiet. A pool that refuses the write only leaves the head due, because an extra request costs less than a decision nobody reads.
    public function settled(string $project, OpenChange $change): void
    {
        $this->settled->save($this->settled->getItem(self::keyOf($project, $change))->set($this->clock->now()->getTimestamp() + self::SETTLED_SECONDS)->expiresAfter(self::SETTLED_SECONDS));
    }

    // Length-prefixed, because a project name and a change address both come from outside and a joined key could name another head.
    private static function keyOf(string $project, OpenChange $change): string
    {
        $parts = array_map(static fn (string $part): string => strlen($part).':'.$part, [$project, $change->id->value, $change->head->hash, (string) $change->updatedAt->getTimestamp()]);

        return 'watcher-owner-decision-read-'.hash('sha256', implode('', $parts));
    }
}
