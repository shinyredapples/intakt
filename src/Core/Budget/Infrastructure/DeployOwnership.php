<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Intakt\Core\Budget\Contract\BudgetServices;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// One flock on the data volume, because the kernel drops it when its process dies: a killed deploy leaves no owner behind, with no expiry or process id to judge.
// PHP's flock rather than Symfony Lock's FlockStore, because FlockStore opens its file without close-on-exec, so a child the deploy runs would keep the lock after the deploy was killed (upstream/lock-flock-store-inherited-by-child/).
final readonly class DeployOwnership
{
    private const string FILE = 'intakt-deploy.lock';

    // Long enough to outwait an intakt:undrain, which holds the lock for one delete, and short enough that a second deploy is refused at once rather than queued behind a deploy that runs for minutes.
    private const int WAIT_SECONDS = 2;

    private const float POLL_SECONDS = 0.05;

    public function __construct(
        #[Autowire(param: BudgetServices::DEPLOY_LOCK_DIRECTORY)]
        private string $directory,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws DeployLockUnreadable
     */
    #[NoDiscard]
    public function claim(): ?DeployLock
    {
        $handle = $this->opened();
        $deadline = $this->clock->now()->modify(sprintf('+%d seconds', self::WAIT_SECONDS));

        while (!$this->locked($handle)) {
            if ($this->clock->now() >= $deadline) {
                fclose($handle);

                return null;
            }

            $this->clock->sleep(self::POLL_SECONDS);
        }

        return new DeployLock($handle);
    }

    /**
     * @param resource $handle
     *
     * @throws DeployLockUnreadable
     */
    private function locked($handle): bool
    {
        if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            return true;
        }

        if (1 === $wouldBlock) {
            return false;
        }

        fclose($handle);

        throw new DeployLockUnreadable(sprintf('The deploy lock in %s could not be taken.', $this->directory));
    }

    /**
     * @return resource
     *
     * @throws DeployLockUnreadable
     */
    private function opened()
    {
        $error = 'no reason given';
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });

        try {
            // "e" sets close-on-exec, so a process the deploy runs does not inherit the lock; "c" creates the file without truncating one another process holds.
            $handle = (is_dir($this->directory) || mkdir($this->directory, 0o777, true) || is_dir($this->directory))
                ? fopen($this->directory.'/'.self::FILE, 'ce')
                : false;
        } finally {
            restore_error_handler();
        }

        if (false === $handle) {
            throw new DeployLockUnreadable(sprintf('The deploy lock in %s could not be opened: %s', $this->directory, $error));
        }

        return $handle;
    }
}
