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

    // Null when another process holds the delivery, or when the id is no row id of the queue table, so a path is only ever built from digits.
    public function hold(string $delivery): ?HeldDelivery
    {
        if (!ctype_digit($delivery)) {
            return null;
        }

        new Filesystem()->mkdir($this->directory);
        $path = $this->directory.'/'.$delivery.self::SUFFIX;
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

    // Under the claim only, because a consumer makes a delivery's file only while it holds the claim, so a file whose lock is free here is left by a consumer that ended.
    public function removeIdle(): void
    {
        $files = glob($this->directory.'/*'.self::SUFFIX);

        foreach (false === $files ? [] : $files as $file) {
            $this->hold(basename($file, self::SUFFIX))?->release();
        }
    }
}
