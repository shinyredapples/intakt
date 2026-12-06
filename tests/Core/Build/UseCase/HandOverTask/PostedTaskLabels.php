<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\HandOverTask;

use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\TaskLabels;
use Override;

// The labels the forge was asked to add, with a failure a test can switch on and off.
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
