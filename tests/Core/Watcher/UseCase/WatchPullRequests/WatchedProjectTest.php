<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedTask;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Watcher\RecordedTitle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WatchedProject::class)]
#[CoversClass(WatchedTask::class)]
#[UsesClass(StartReview::class)]
#[UsesClass(StartReviewAtHead::class)]
#[UsesClass(RequestedRound::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(Labels::class)]
#[UsesClass(OpenChange::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ChangeText::class)]
final class WatchedProjectTest extends TestCase
{
    public function testTheRoundStartsWithTheSteeringLabelsItWasGiven(): void
    {
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', new RecordedTitle());

        $start = $project->startAt($this->open(), $project->taskAt($this->open()), new Labels('review:full'));

        self::assertTrue($start->start->labels->contains('review:full'));
    }

    public function testARoundWithoutLabelsStartsWithNone(): void
    {
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', new RecordedTitle());

        $start = $project->startAt($this->open(), $project->taskAt($this->open()));

        self::assertFalse($start->start->labels->contains('review:full'));
    }

    public function testTheTaskIsThePublishedTitleThenABlankLineThenTheConfiguredInstruction(): void
    {
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', new RecordedTitle('fix: stop the leak'));

        $start = $project->startAt($this->open(), $project->taskAt($this->open()));

        self::assertSame("fix: stop the leak\n\nReview it.", $start->start->task);
    }

    public function testTheTaskAsksForTheTitleOfTheStartedPullRequestInItsProject(): void
    {
        $texts = $this->createMock(ChangeTexts::class);
        $texts->expects($this->once())->method('publishedOf')->with('alpha', new ChangeId('7'))->willReturn(new ChangeText('feat: seven', ''));

        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', $texts);
        $project->startAt($this->open(), $project->taskAt($this->open()));
    }

    public function testATaskThatIsNeverUsedReadsNoTitle(): void
    {
        $texts = $this->createMock(ChangeTexts::class);
        $texts->expects($this->never())->method('publishedOf');

        new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', $texts)->taskAt($this->open());
    }

    public function testOneTaskUsedForTwoStartsReadsTheTitleOnce(): void
    {
        $texts = $this->createMock(ChangeTexts::class);
        $texts->expects($this->once())->method('publishedOf')->willReturn(new ChangeText('feat: seven', ''));
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', $texts);
        $task = $project->taskAt($this->open());

        $first = $project->startAt($this->open(), $task, new Labels('review:full'));
        $second = $project->startAt($this->open(), $task);

        self::assertSame($first->start->task, $second->start->task);
    }

    private function open(): OpenChange
    {
        return new OpenChange(new ChangeId('7'), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-11-02T09:00:00Z'));
    }
}
