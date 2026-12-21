<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Watcher\Contract\WatchTick;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\GitHubForge\Contract\GitHubForgeServices;
use Intakt\Plugin\GitHubForge\Domain\RateLimitReading;
use InvalidArgumentException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

// Asked by routine reads only, so the last share of an installation's hour stays for the calls a merge, a review or a notice needs.
final readonly class BudgetReserve
{
    public function __construct(
        #[Autowire(service: GitHubForgeServices::RATE_LIMITS)]
        private CacheItemPoolInterface $pool,
        private RateLimitReadings $readings,
        private InstallationTokens $tokens,
        private ClockInterface $clock,
        private LockFactory $locks,
        #[Autowire(param: GitHubForgeServices::RESERVE_PERCENT)]
        private int $percent,
    ) {
        if ($percent < 0 || $percent > 100) {
            throw new InvalidArgumentException(sprintf('The GitHub reserve must be a share from 0 to 100 percent, not %d.', $percent));
        }
    }

    /**
     * @throws ForgeRateLimited
     */
    public function admitListing(string $project): void
    {
        $installationId = $this->tokens->installationId;
        $reading = $this->readings->latest($installationId);

        if ($reading instanceof RateLimitReading && $this->isInForce($reading)) {
            $this->takeTheListingOfThisTick(self::slotKey($installationId, $project), $reading->resetsAt);
        }
    }

    // Refused outright below the reserve, because these reads only inform the owner and the last share of the hour belongs to the heads.
    /**
     * @throws ForgeRateLimited
     */
    public function admitInformational(): void
    {
        $reading = $this->readings->latest($this->tokens->installationId);

        if ($reading instanceof RateLimitReading && $this->isInForce($reading)) {
            throw new ForgeRateLimited($reading->resetsAt);
        }
    }

    public function isInForce(RateLimitReading $reading): bool
    {
        return $reading->isBelowShare($this->percent);
    }

    // One slot per project, because each project's tick lists once and a shared slot would leave every project but the first unwatched until the reset.
    public static function slotKey(string $installationId, string $project): string
    {
        return 'github-reserve-listing-'.hash('sha256', strlen($installationId).':'.$installationId.strlen($project).':'.$project);
    }

    /**
     * @throws ForgeRateLimited
     */
    private function takeTheListingOfThisTick(string $key, DateTimeImmutable $resetsAt): void
    {
        $lock = $this->locks->createLock($key);

        // Not waited for, because a held lock means another process is taking this tick's listing.
        if (!$lock->acquire(false)) {
            throw new ForgeRateLimited($resetsAt);
        }

        try {
            $item = $this->pool->getItem($key);
            $now = $this->clock->now();
            $due = $item->get();
            $tickSeconds = $now->getTimestamp() - $now->modify('-'.WatchTick::INTERVAL)->getTimestamp();
            $due = $item->isHit() && is_int($due) ? $due : $now->getTimestamp();

            // Counted from when the listing was due, not when it ran, so a tick handled late (behind another project's on the serial consumer) keeps the next tick's listing and an early one adds none; the half tick is the lateness a listing may make up, compared with the clock because the cache expiry runs on system time.
            if ($now->getTimestamp() <= $due - intdiv($tickSeconds, 2)) {
                throw new ForgeRateLimited($resetsAt);
            }

            $dueNext = max($now->getTimestamp(), $due) + $tickSeconds;

            // Kept until its due time (up to a tick and a half) rather than for a tick, because a slot that expires before it forgets the debt an early listing left behind. Refused when unrecorded, because a slot nobody can see would admit every later listing too.
            if (!$this->pool->save($item->set($dueNext)->expiresAfter($dueNext - $now->getTimestamp()))) {
                throw new ForgeRateLimited($resetsAt);
            }
        } finally {
            $lock->release();
        }
    }
}
