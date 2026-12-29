<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Domain\BuildRemainder;
use Intakt\Core\Build\UseCase\BuildTask\FileBuildRemainder;
use Intakt\Plugin\GitHubForge\Contract\IssueLabels;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\GitHubForge\Infrastructure\CreatedParts;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskParts;
use Intakt\Tests\Plugin\GitHubForge\ScriptedIssueTracker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

// On the real filing over a scripted GitHub that honors `since`, because the search bound is what a retry depends on.
#[CoversClass(FileBuildRemainder::class)]
#[UsesClass(BuildRemainder::class)]
#[UsesClass(CreatedParts::class)]
#[UsesClass(GitHubTaskParts::class)]
final class FileBuildRemainderTest extends TestCase
{
    public function testARetryAfterALostAnswerFindsTheRemainderAlthoughTheTaskWasUpdatedDaysLater(): void
    {
        $tracker = new ScriptedIssueTracker();
        $tracker->answerToAStoredCreate = 502;
        $lost = $this->filed($tracker, new DateTimeImmutable('2026-11-28T11:00:00Z'));
        $tracker->answerToAStoredCreate = null;

        $retried = $this->filed($tracker, new DateTimeImmutable('2026-12-05T09:00:00Z'));

        self::assertSame('the remainder was not filed as a follow-up issue, so nothing is pushed: GitHub answered 502 to a write.', $lost);
        self::assertNull($retried);
        self::assertCount(1, $tracker->filed());
        self::assertTrue($tracker->parts()->isFiledPart(ScriptedIssueTracker::PROJECT, 1));
    }

    private function filed(ScriptedIssueTracker $tracker, DateTimeImmutable $taskUpdatedAt): ?string
    {
        $task = new ListedIssue(42, 'Add the export', 'Build it.', new IssueLabels('ready'), 'owner', $taskUpdatedAt, null, false);

        return new FileBuildRemainder($tracker->parts())->filed(ScriptedIssueTracker::PROJECT, $task, BuildRemainder::fromHandedBack('{"title":"Add the export screen","body":"Build it."}'));
    }
}
