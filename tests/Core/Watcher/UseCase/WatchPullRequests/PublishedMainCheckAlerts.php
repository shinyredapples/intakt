<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\Forge\Contract\MainCheckAlerts;
use Override;

// Keeps every alert it was given and answers with one issue number, so a test reads what the watcher published and how often.
final class PublishedMainCheckAlerts implements MainCheckAlerts
{
    /** @var list<MainCheckAlert> */
    public array $published = [];

    /** @var list<?int> */
    public array $recorded = [];

    public ?ForgeWriteFailed $failure = null;

    // Run inside the publication, so a test can force another tick to overlap it.
    public ?Closure $whilePublishing = null;

    #[Override]
    public function publish(string $project, MainCheckAlert $alert, ?int $recorded): int
    {
        if ($this->whilePublishing instanceof Closure) {
            ($this->whilePublishing)();
        }

        if ($this->failure instanceof ForgeWriteFailed) {
            throw $this->failure;
        }

        $this->published[] = $alert;
        $this->recorded[] = $recorded;

        return 7;
    }
}
