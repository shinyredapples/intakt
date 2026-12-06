<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;

// Apart from the comments, because a label is a state of the task and a comment is a message to its author.
interface TaskLabels
{
    // Adding a label the issue already holds changes nothing, so a retry after a failed answer is safe.
    /**
     * @throws ForgeWriteFailed
     */
    public function add(string $project, int $number, string $label): void;
}
