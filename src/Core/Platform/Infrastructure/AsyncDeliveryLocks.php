<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use Intakt\Core\Platform\Contract\PlatformServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

// A file lock dies with its process, so a delivery whose lock is free has no living consumer. The delivery files are made and removed here, because Symfony's FlockStore keeps every file it ever made, and one per queued message would pile up.
final readonly class AsyncDeliveryLocks
{
    private const string CLAIM = 'intakt-async-claim';

    private const string SUFFIX = '.lock';

    public function __construct(
        private LockFactory $locks,
        #[Autowire(param: PlatformServices::ASYNC_DELIVERY_LOCKS)]
        private string $directory,
    ) {
    }

    // Taken by a consumer from Doctrine's receipt until its delivery lock is held, and by recovery for its whole run, so recovery never sees a row marked delivered whose lock is not held yet.
    public function claim(): LockInterface
    {
        $claim = $this->locks->createLock(self::CLAIM, ttl: null);
        $claim->acquire(blocking: true);

        return $claim;
    }

    // Null only when the id is no row id of the queue table, so a path is only ever built from digits. Each hold has a file of its own, because Doctrine hands a delivery out again after redeliver_timeout while its first consumer may still work on it, and either consumer's lock must keep recovery away.
    public function hold(string $delivery): ?HeldDelivery
    {
        if (!ctype_digit($delivery)) {
            return null;
        }

        $this->makeDirectory();

        return $this->lockedAt($this->directory.'/'.$delivery.'-'.bin2hex(random_bytes(8)).self::SUFFIX);
    }

    // The locks of every consumer of the delivery, or null as soon as one is alive, so a delivery is given back only when none of its consumers is left.
    /**
     * @return ?list<HeldDelivery>
     */
    public function holdWhenNoConsumerIsAlive(string $delivery): ?array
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

        return $held;
    }

    // Under the claim only, because a consumer makes a delivery's file only while it holds the claim, so a file whose lock is free here is left by a consumer that ended.
    public function removeIdle(): void
    {
        foreach ($this->lockFiles() as $file) {
            $this->lockedAt($file)?->release();
        }
    }

    // Listed by name inside the literal directory, because glob() reads brackets and braces in an install path as pattern syntax. Made first instead of checked with is_dir(), because is_dir() is also false behind a parent without search permission, where a consumer may still hold its lock; making it there fails, and the failure stops recovery.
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
            if (str_ends_with($name, self::SUFFIX)) {
                $files[] = $this->directory.'/'.$name;
            }
        }

        return $files;
    }

    private function makeDirectory(): void
    {
        new Filesystem()->mkdir($this->directory);
    }

    // Null when another process holds the file, because a file lock is exclusive per open file; one removed meanwhile is made again so the lock is never taken on a deleted path.
    private function lockedAt(string $path): ?HeldDelivery
    {
        $handle = fopen($path, 'c');

        if (false === $handle) {
            throw new IOException(sprintf('The delivery lock "%s" could not be opened.', $path), path: $path);
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return new HeldDelivery($path, $handle);
    }
}
