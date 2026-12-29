<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\UseCase\TaskReport;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The console builds this object per run for #[MapInput], so the container has no reason to hold it.
#[Exclude]
final class TaskReportInput
{
    #[Argument('The project, as named in the configuration')]
    public string $project;

    #[Option('End of the week as a moment with offset, for example 2026-11-09T00:00:00Z; the week is the seven days before it (default: now)')]
    public ?string $until = null;

    #[Option('The account that opens the other loop\'s pull requests, as GitHub names their author, for example my-loop[bot]; adds that loop\'s tasks and both sides\' totals')]
    public ?string $loop = null;
}
