<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use RuntimeException;

// Chained to a failed read that GitHub answered as moved, unknown or deleted, because only such a number can be given up on without risking a second issue beside it.
final class IssueNotThere extends RuntimeException
{
}
