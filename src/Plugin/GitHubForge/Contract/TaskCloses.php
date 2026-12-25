<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;

// Apart from the comments, because plain code closes an issue in two cases only: an umbrella whose parts are all closed, and a task whose change landed on main.
interface TaskCloses
{
    // The comment first and once per key, then the close as completed, because a close whose comment failed would leave the issue out of every later listing with no word of why; a retry finds the comment and only closes. Busy while another run closes the same issue, and Reopened when the issue carries the comment and was reopened, because a person undid that close.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function closeAsCompleted(string $project, int $number, KeyedComment $comment): CloseOutcome;

    // Asked of the forge for this one issue, because its absence from a listing also means it was transferred away or filed after the listing was read.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function isClosedHere(string $project, int $number): bool;
}
