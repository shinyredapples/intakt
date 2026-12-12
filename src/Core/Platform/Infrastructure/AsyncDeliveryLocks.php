<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Platform\Contract\PlatformServices;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use UnexpectedValueException;

// A file lock dies with its process, so a delivery whose lock is free has no living consumer. The delivery files are made and removed here, because Symfony's FlockStore keeps every file it ever made, and one per queued message would pile up.
final readonly class AsyncDeliveryLocks
{
    private const string CLAIM = 'intakt-async-claim';

    private const string DELIVERY_FILE = '/^\d+-[0-9a-f]+\.lock$/';

    private const string SUFFIX = '.lock';

    private const string LONGEST_CLAIM_WAIT = '+30 seconds';

    private const float CLAIM_POLL_SECONDS = 0.01;

    private const string DELIVERED_AT = '!Y-m-d H:i:s';

    private const string DELIVERED_AT_READ = 'Y-m-d H:i:s';

    public function __construct(
        #[Autowire(param: PlatformServices::ASYNC_DELIVERY_LOCKS)]
        private string $directory,
        private ClockInterface $clock,
    ) {
    }

    // Taken by a consumer from Doctrine's receipt until its delivery lock is held, and by recovery for its whole run, so recovery never sees a row marked delivered whose lock is not held yet. From a store in the delivery directory, because a second container on the same volume must see this claim as it sees the delivery files. Waited for at most 30 seconds, because a holder keeps it for one fetch or one recovery pass only, and a holder that never lets go must end the start or the worker with a reason instead of hanging it.
    public function claim(): LockInterface
    {
        $this->makeDirectory();
        $claim = new LockFactory(new FlockStore($this->directory))->createLock(self::CLAIM, ttl: null);
        $deadline = $this->clock->now()->modify(self::LONGEST_CLAIM_WAIT);

        while (!$claim->acquire()) {
            if ($this->clock->now() >= $deadline) {
                throw new LockConflictedException(sprintf('The claim on the async queue in "%s" stayed taken for 30 seconds.', $this->directory));
            }

            $this->clock->sleep(self::CLAIM_POLL_SECONDS);
        }

        return $claim;
    }

    // Refused instead of returning nothing, because a consumer that works on a delivery without its lock is one recovery would give back. Only for a row id of the queue table, so a path is only ever built from digits. Each hold has a file of its own, because Doctrine hands a delivery out again after redeliver_timeout while its first consumer may still work on it, and either consumer's lock must keep recovery away.
    public function hold(string $delivery): HeldDelivery
    {
        if (!ctype_digit($delivery)) {
            throw new UnexpectedValueException(sprintf('The async delivery "%s" is no row id of the queue table, so it cannot be held.', $delivery));
        }

        $this->makeDirectory();
        $path = $this->directory.'/'.$delivery.'-'.bin2hex(random_bytes(8)).self::SUFFIX;

        return $this->lockedAt($path) ?? throw new IOException(sprintf('The delivery lock "%s" is held by another process.', $path), path: $path);
    }

    // The locks of every consumer of the delivery, or null as soon as one is alive, so a delivery is given back only when none of its consumers is left. Empty unless a free file was written at or after the row's current delivered_at, because a file carries only the row id: one left by a killed consumer of an earlier delivery says nothing about a consumer without delivery locks that took the row again after redeliver_timeout.
    /**
     * @return ?list<HeldDelivery>
     */
    public function holdWhenNoConsumerIsAlive(string $delivery, string $deliveredAt): ?array
    {
        $prefix = $delivery.'-';
        $files = ctype_digit($delivery)
            ? array_filter($this->lockFiles(), static fn (string $file): bool => str_starts_with(basename($file), $prefix))
            : [];
        $held = [];

        foreach ($files as $file) {
            $lock = $this->lockedAt($file);

            if (!$lock instanceof HeldDelivery) {
                array_map(static fn (HeldDelivery $each) => $each->release(), $held);

                return null;
            }

            $held[] = $lock;
        }

        if (!$this->anyWrittenSince($files, $deliveredAt)) {
            array_map(static fn (HeldDelivery $each) => $each->release(), $held);

            return [];
        }

        return $held;
    }

    // Under the claim only, because a consumer makes a delivery's file only while it holds the claim, so a file whose lock is free here is left by a consumer that ended.
    public function removeIdle(): void
    {
        foreach ($this->lockFiles() as $file) {
            $this->lockedAt($file)?->release();
        }
    }

    // Listed by name inside the literal directory, because glob() reads brackets and braces in an install path as pattern syntax; only delivery files, because the claim's own file lies beside them. Made first instead of checked with is_dir(), because is_dir() is also false behind a parent without search permission, where a consumer may still hold its lock; making it there fails, and the failure stops recovery.
    /**
     * @return list<string>
     */
    private function lockFiles(): array
    {
        $this->makeDirectory();
        $names = @scandir($this->directory);

        if (false === $names) {
            throw new IOException(sprintf('The delivery lock directory "%s" could not be read.', $this->directory), path: $this->directory);
        }

        $files = [];

        foreach ($names as $name) {
            if (1 === preg_match(self::DELIVERY_FILE, $name)) {
                $files[] = $this->directory.'/'.$name;
            }
        }

        return $files;
    }

    // At whole seconds in UTC, the way Doctrine stores delivered_at; a time that does not read back exactly, or a file whose time cannot be read, counts as not written since, because doubt must leave the row to redeliver_timeout.
    /**
     * @param array<string> $files
     */
    private function anyWrittenSince(array $files, string $deliveredAt): bool
    {
        $delivered = DateTimeImmutable::createFromFormat(self::DELIVERED_AT, $deliveredAt, new DateTimeZone('UTC'));

        if (false === $delivered || $delivered->format(self::DELIVERED_AT_READ) !== $deliveredAt) {
            return false;
        }

        clearstatcache();

        $since = $delivered->getTimestamp();

        return array_any($files, static function (string $file) use ($since): bool {
            $written = @filemtime($file);

            return false !== $written && $written >= $since;
        });
    }

    private function makeDirectory(): void
    {
        new Filesystem()->mkdir($this->directory);
    }

    // Null only when another process holds the file, because a file lock is exclusive per open file; any other failure throws, because it says nothing about a consumer. One removed meanwhile is made again so the lock is never taken on a deleted path. Closed on exec, because a job a consumer starts would otherwise inherit the lock and keep a killed consumer's delivery looking alive while the job runs.
    private function lockedAt(string $path): ?HeldDelivery
    {
        $handle = @fopen($path, 'ce');

        if (false === $handle) {
            throw new IOException(sprintf('The delivery lock "%s" could not be opened.', $path), path: $path);
        }

        $taken = false;

        if (!flock($handle, LOCK_EX | LOCK_NB, $taken)) {
            fclose($handle);

            return 1 === $taken ? null : throw new IOException(sprintf('The delivery lock "%s" could not be locked.', $path), path: $path);
        }

        return new HeldDelivery($path, $handle);
    }
}
