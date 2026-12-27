<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Platform\Contract\PlatformServices;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Beside the schedules' checkpoints, because a tick can end its process: a schedule that is overdue at each start always begins with its first message, so a message fixed to one project would never reach the second (#6115).
final readonly class ProjectTurns
{
    private const string LAST = 'watcher_last_project';

    public function __construct(
        private WatchedProjects $projects,
        #[Autowire(service: PlatformServices::SCHEDULE_CHECKPOINTS)]
        private CacheItemPoolInterface $checkpoints,
    ) {
    }

    // Kept before the look and not after it, because a look that kills its process must not be the first one again.
    /**
     * @return list<WatchPullRequests>
     */
    public function next(): array
    {
        $names = $this->projects->names();
        if ([] === $names) {
            return [];
        }
        $last = $this->checkpoints->getItem(self::LAST);
        $position = array_search($last->get(), $names, true);
        // Back to the first project, because the last one may no longer be watched.
        $next = $names[false === $position ? 0 : ($position + 1) % count($names)];
        if (!$this->checkpoints->save($last->set($next))) {
            throw ProjectTurnNotKept::of($next);
        }

        return [new WatchPullRequests($next)];
    }
}
