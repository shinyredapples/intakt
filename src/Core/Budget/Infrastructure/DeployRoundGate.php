<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Closure;
use Intakt\Core\Budget\Contract\RoundAdmission;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartRefused;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

// A round opens under the shared lock and a drained deploy runs its command under the exclusive one, so a round admitted before the deploy closed the gate is recorded before the deploy counts again, and no round opens while the command runs. An operating-system lock beside the deploy lock, so a killed deploy opens the gate with its process.
#[AsAlias(RoundAdmission::class)]
final readonly class DeployRoundGate implements RoundAdmission
{
    private const string FILE = 'intakt-deploy-rounds.lock';

    public function __construct(
        #[Autowire('%kernel.share_dir%/deploy')]
        private string $directory,
    ) {
    }

    #[Override]
    public function whileAdmitted(Closure $open): mixed
    {
        $lock = $this->open();

        try {
            if (!$this->tryToTake($lock, LOCK_SH | LOCK_NB)) {
                throw new StartRefused(StartDecision::Draining);
            }

            return $open();
        } finally {
            fclose($lock);
        }
    }

    // Tried without waiting, because a round holds the gate only while it is recorded and the deploy counts again once it is.
    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws RoundOpening
     * @throws DeployLockUnreadable
     */
    public function whileClosed(Closure $work): mixed
    {
        $lock = $this->open();

        try {
            if (!$this->tryToTake($lock, LOCK_EX | LOCK_NB)) {
                throw RoundOpening::at($this->lockFile());
            }

            return $work();
        } finally {
            fclose($lock);
        }
    }

    /**
     * @return resource
     */
    private function open(): mixed
    {
        try {
            new Filesystem()->mkdir($this->directory);
        } catch (IOException $failure) {
            throw DeployLockUnreadable::at($this->lockFile(), $failure->getMessage());
        }

        // Checked before opening, because opening a FIFO without a reader blocks before the non-blocking lock is ever tried.
        if (file_exists($this->lockFile()) && !is_file($this->lockFile())) {
            throw DeployLockUnreadable::at($this->lockFile(), 'it is not a regular file');
        }

        // Close-on-exec ("e"), because the deploy command must not inherit the closed gate and keep it shut after the deploy was killed.
        $lock = @fopen($this->lockFile(), 'ce');

        if (false === $lock) {
            throw DeployLockUnreadable::at($this->lockFile(), error_get_last()['message'] ?? 'unknown reason');
        }

        return $lock;
    }

    /**
     * @param resource $lock
     * @param 5|6      $operation
     */
    private function tryToTake(mixed $lock, int $operation): bool
    {
        if (flock($lock, $operation, $wouldBlock)) {
            return true;
        }

        if (1 === $wouldBlock) {
            return false;
        }

        throw DeployLockUnreadable::at($this->lockFile(), error_get_last()['message'] ?? 'unknown reason');
    }

    private function lockFile(): string
    {
        return $this->directory.'/'.self::FILE;
    }
}
