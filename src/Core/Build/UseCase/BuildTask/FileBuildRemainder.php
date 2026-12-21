<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Domain\BuildRemainder;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\IssueLabels;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\GitHubForge\Contract\PartIssue;
use Intakt\Plugin\GitHubForge\Contract\TaskParts;

// The work a build left out for size becomes one ready issue, filed by plain code before the smaller head is pushed, so the remainder is never lost and never grows the pull request.
final readonly class FileBuildRemainder
{
    public const string LABEL = 'ready';

    private const string MARKER_OPENS = '<!-- intakt:remainder ';

    public function __construct(private TaskParts $parts)
    {
    }

    // The failure's text, or null when no remainder was handed back or the issue exists, because a create whose answer was lost is found again by its marker on the retry and filed no second time.
    public function filed(string $project, ListedIssue $task, ?BuildRemainder $remainder): ?string
    {
        if (!$remainder instanceof BuildRemainder) {
            return null;
        }

        $body = sprintf("Remainder of #%d, handed over by its build because the whole change would have crossed the build size target.\n\n%s", $task->number, $remainder->body);

        try {
            (void) $this->parts->fileOnce($project, new PartIssue($remainder->title, $body, $this->markerOf($project, $task, $remainder), new IssueLabels(self::LABEL), $task->updatedAt));
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited $failure) {
            return 'the remainder was not filed as a follow-up issue, so nothing is pushed: '.$failure->getMessage();
        }

        return null;
    }

    // Hashed from the parts as JSON, because the title is untrusted and a joined string could collide with another task's; the title is part of it, so a rework that hands over other work files its own issue.
    private function markerOf(string $project, ListedIssue $task, BuildRemainder $remainder): string
    {
        return self::MARKER_OPENS.hash('sha256', json_encode([$project, $task->number, $remainder->title], JSON_THROW_ON_ERROR)).' -->';
    }
}
