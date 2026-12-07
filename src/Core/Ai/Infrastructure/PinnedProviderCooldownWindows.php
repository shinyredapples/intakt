<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AiServices;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\PinnedProviderCooldownNotSaved;
use Intakt\Core\Ai\Contract\PinnedProviderCooldowns;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Throwable;

// The end of each window in the cache every worker shares, judged against the clock, so all reviewers wait for the same pinned provider together.
#[AsAlias(PinnedProviderCooldowns::class)]
final readonly class PinnedProviderCooldownWindows implements PinnedProviderCooldowns
{
    private const string PREFIX = 'pinned-provider-cooldown-';

    private const int MICROSECONDS = 1000000;

    public function __construct(
        #[Autowire(service: AiServices::ACCOUNT_COOLDOWNS)]
        private CacheItemPoolInterface $pool,
        private ClockInterface $clock,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    public function coolDown(PinnedProvider $provider, int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        $until = $this->clock->now()->modify(sprintf('+%d seconds', min(AccountCooldowns::LONGEST_SECONDS, $seconds)));

        try {
            $saved = $this->extend($provider, $until);
            // Boundary: a lock or cache that fails is a window not saved, so the caller handles one exception and still cools the account and passes on the provider's 429.
        } catch (Throwable $failure) {
            throw new PinnedProviderCooldownNotSaved($provider, $failure);
        }

        if (!$saved) {
            throw new PinnedProviderCooldownNotSaved($provider);
        }
    }

    // The item has no expiry and the clock alone decides, because the cache would judge an expiry by the system time; one item per pinned provider, overwritten by a later window, so they do not pile up.
    public function isCoolingDown(PinnedProvider $provider): bool
    {
        $until = $this->endOf($this->keyOf($provider));

        return $until instanceof DateTimeImmutable && $this->clock->now() < $until;
    }

    public function isCoolingDownSince(PinnedProvider $provider, DateTimeImmutable $readAt): bool
    {
        $window = $this->windowOf($this->keyOf($provider));

        return $window instanceof PinnedWindow && $window->savedAt instanceof DateTimeImmutable && $window->savedAt <= $readAt && $this->clock->now() < $window->until;
    }

    // Rounded up from the stored end, so 1.2 seconds left is a wait of 2 and a full day read at once is still at most AccountCooldowns::LONGEST_SECONDS.
    public function secondsUntilFree(PinnedProvider $provider): int
    {
        $until = $this->endOf($this->keyOf($provider));
        if (!$until instanceof DateTimeImmutable) {
            return 0;
        }

        // In whole microseconds, because a float of the timestamp loses them and could round a full day up to a second more.
        $now = $this->clock->now();
        $left = ($until->getTimestamp() - $now->getTimestamp()) * self::MICROSECONDS + (int) $until->format('u') - (int) $now->format('u');

        return 0 < $left ? intdiv($left + self::MICROSECONDS - 1, self::MICROSECONDS) : 0;
    }

    public function freeAt(PinnedProvider $provider): ?DateTimeImmutable
    {
        $until = $this->endOf($this->keyOf($provider));

        return $until instanceof DateTimeImmutable && $this->clock->now() < $until ? $until : null;
    }

    private function endOf(string $key): ?DateTimeImmutable
    {
        return $this->windowOf($key)?->until;
    }

    // An end saved before windows carried their save instant reads as one without an instant, so it still holds the provider but never explains a wait read.
    private function windowOf(string $key): ?PinnedWindow
    {
        $window = $this->pool->getItem($key)->get();

        return match (true) {
            $window instanceof PinnedWindow => $window,
            $window instanceof DateTimeImmutable => new PinnedWindow($window, null),
            default => null,
        };
    }

    // Hashed, because a router provider name comes from a model id and may hold characters PSR-6 reserves in keys.
    private function keyOf(PinnedProvider $provider): string
    {
        return self::PREFIX.hash('xxh128', $provider->key());
    }

    // True when a running window already ends as late, because answers in flight arrive in any order and the later end must stay; a kept window keeps its save instant, because its end is the one every read since then has seen.
    private function extend(PinnedProvider $provider, DateTimeImmutable $until): bool
    {
        $key = $this->keyOf($provider);

        // Under the lock every worker takes, because two answers in flight could otherwise replace a later end with an earlier one.
        $lock = $this->locks->createLock($key);
        $lock->acquire(true);

        try {
            $running = $this->endOf($key);
            if ($running instanceof DateTimeImmutable && $running >= $until) {
                return true;
            }

            // Saved first without an instant and then with the clock read once that save returned, because a save that stalls past a wait read must not count as seen by it.
            if (!$this->pool->save($this->pool->getItem($key)->set(new PinnedWindow($until, null)))) {
                return false;
            }

            $this->stamp($provider, $until);

            return true;
        } finally {
            $lock->release();
        }
    }

    // The first save already holds the pin, so a stamping save the cache refuses or fails leaves an end that holds the provider but never reads as a limit, and the window still counts as saved.
    private function stamp(PinnedProvider $provider, DateTimeImmutable $until): void
    {
        $key = $this->keyOf($provider);

        try {
            $stamped = $this->pool->save($this->pool->getItem($key)->set(new PinnedWindow($until, $this->clock->now())));
            // Boundary: logs the failed stamp and keeps the saved pin, because reporting it as not saved would cool and mark the whole account for one pinned provider's 429.
        } catch (Throwable $failure) {
            $this->logger->warning('The save instant of pinned provider {provider} could not be saved.', ['provider' => $provider->key(), 'exception' => $failure]);

            return;
        }

        if (!$stamped) {
            $this->logger->warning('The save instant of pinned provider {provider} could not be saved.', ['provider' => $provider->key()]);
        }
    }
}
