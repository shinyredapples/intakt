<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class WatchedProjects
{
    /**
     * @param array<string, array{repository: string, base: string, task: string, github?: string}> $projects
     */
    public function __construct(
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
        private ChangeTexts $texts,
        private AuthorTrust $authors,
    ) {
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(strval(...), array_keys($this->projects));
    }

    public function named(string $name): WatchedProject
    {
        $project = $this->projects[$name] ?? throw ProjectNotWatched::named($name);

        return new WatchedProject($name, new ChangeSource($project['repository'], $project['base']), $project['task'], $this->texts, $this->authors);
    }
}
