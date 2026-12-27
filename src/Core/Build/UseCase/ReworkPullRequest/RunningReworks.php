<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Infrastructure\CloseOnExecFlockStore;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\PersistingStoreInterface;

// One lock per pull request and head, apart from the decision lock, because a run holds its lock through the whole build while a hold of the head takes the decision lock.
final readonly class RunningReworks
{
    public function __construct(
        #[Autowire(service: CloseOnExecFlockStore::class)]
        private PersistingStoreInterface $store,
    ) {
    }

    // Null while another run of the head is going, because only a lock store that fails leaves the request undecided.
    /**
     * @throws ReworkNotDecided
     */
    public function start(ReworkRequest $request, OpenChange $change): ?LockInterface
    {
        // Both parts have a fixed length, so no pull request and head share a name with another pair.
        $run = new LockFactory($this->store)->createLock(ReworkRuns::subjectOf($change).'-'.$change->head->hash, ttl: null);

        try {
            return $run->acquire() ? $run : null;
        } catch (ExceptionInterface $failure) {
            throw ReworkNotDecided::runLockFailed($request, $failure);
        }
    }
}
