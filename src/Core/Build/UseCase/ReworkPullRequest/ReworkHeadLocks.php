<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\PushedHeadClaim;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

// The run locks of one rework run: the sent-back head's and one per head the run pushes, because a push at a limit moves the pull request to a new head while the run goes on.
#[Exclude]
final class ReworkHeadLocks implements PushedHeadClaim
{
    /** @var array<string, LockInterface> */
    private array $held = [];

    public function __construct(
        private readonly LockFactory $locks,
        private readonly string $subject,
    ) {
    }

    // False while another run holds the head; a head this run holds already stays held, because a second lock of one name would conflict with the first.
    /**
     * @throws LockAcquiringException
     */
    public function take(string $head): bool
    {
        if (isset($this->held[$head])) {
            return true;
        }

        // Both parts have a fixed length, so no pull request and head share a name with another pair.
        $lock = $this->locks->createLock($this->subject.'-'.$head, ttl: null);

        if (!$lock->acquire()) {
            return false;
        }

        $this->held[$head] = $lock;

        return true;
    }

    #[Override]
    public function claim(string $head): void
    {
        try {
            $taken = $this->take($head);
        } catch (ExceptionInterface $failure) {
            throw BranchNotPushed::because('the run lock of the new head failed: '.$failure->getMessage(), $failure);
        }

        if (!$taken) {
            throw BranchNotPushed::because('another rework run holds the new head');
        }
    }

    public function release(): void
    {
        foreach ($this->held as $lock) {
            $lock->release();
        }

        $this->held = [];
    }
}
