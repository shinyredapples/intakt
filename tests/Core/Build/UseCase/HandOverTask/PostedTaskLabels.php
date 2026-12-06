<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\HandOverTask;

use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\TaskLabels;
use Override;

// Records the labels added, because a test must see how many writes the forge would get; it can fail on demand to stop a hand-over at the label.
final class PostedTaskLabels implements TaskLabels
{
    /**
     * @var list<array{string, int, string}>
     */
    public array $added = [];

    public bool $failing = false;

    #[Override]
    public function add(string $project, int $number, string $label): void
    {
        if ($this->failing) {
            throw new ForgeWriteFailed('GitHub answered 502 to a write.');
        }

        $this->added[] = [$project, $number, $label];
    }
}
