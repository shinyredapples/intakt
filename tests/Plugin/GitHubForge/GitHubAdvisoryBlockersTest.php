<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\AdvisoryBlocker;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubAdvisoryBlockers;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\IssueMark;
use Intakt\Plugin\GitHubForge\Infrastructure\MarkedIssues;
use Intakt\Plugin\GitHubForge\Infrastructure\OwnIssues;
use Intakt\Plugin\GitHubForge\Infrastructure\OwnMark;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(GitHubAdvisoryBlockers::class)]
#[CoversClass(MarkedIssues::class)]
#[CoversClass(IssueMark::class)]
#[CoversClass(OwnIssues::class)]
#[CoversClass(OwnMark::class)]
#[UsesClass(AdvisoryBlocker::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(WatchedRepositories::class)]
final class GitHubAdvisoryBlockersTest extends TestCase
{
    private ScriptedIssueTracker $tracker;

    public function testTheSameSetFindsTheOpenBlockerIssueAndLeavesItUntouched(): void
    {
        $first = $this->file('widget', 'set-a');
        $filed = $this->tracker->filed();

        self::assertSame([1, 1], [$first, $this->file('widget', 'set-a')]);
        self::assertSame($filed, $this->tracker->filed());
        self::assertSame([['name' => 'blocker']], $filed[0]['labels'] ?? null);
    }

    public function testABlockerIssuePutsAnotherProjectsReferenceInBackticksAndKeepsItsMarkerLast(): void
    {
        $this->blockers()->fileOnce('widget', new AdvisoryBlocker('set-a', 'Update twig/twig', 'Fixed by twigphp/Twig#4000, see #7.'), null);

        self::assertSame("Fixed by `twigphp/Twig#4000`, see #7.\n\n<!-- intakt:advisory-blocker:".hash('sha256', '6:widgetset-a').' -->', $this->tracker->filed()[0]['body'] ?? null);
    }

    public function testAnotherSetOrAnotherProjectOfTheRepositoryGetsAnIssueOfItsOwn(): void
    {
        self::assertSame([1, 2, 3], [$this->file('widget', 'set-a'), $this->file('widget', 'set-b'), $this->file('gadget', 'set-a')]);
    }

    public function testAClosedIssueOfTheSetDoesNotStopANewOne(): void
    {
        $this->file('widget', 'set-a');
        $this->tracker->changed(0, ['state' => 'closed']);

        self::assertSame(2, $this->file('widget', 'set-a', 1));
    }

    public function testAPersonsIssueThatCopiesTheMarkerDoesNotCount(): void
    {
        $this->file('widget', 'set-a');
        $this->tracker->changed(0, ['user' => ['login' => 'stranger', 'type' => 'User']]);

        self::assertSame(2, $this->file('widget', 'set-a'));
    }

    public function testTheRecordedIssueThatLostItsLabelIsStillFound(): void
    {
        $this->file('widget', 'set-a');
        $this->tracker->changed(0, ['labels' => []]);

        self::assertSame(1, $this->file('widget', 'set-a', 1));
    }

    public function testABlockerGitHubFiledWithoutItsLabelIsNotFiledAgain(): void
    {
        $this->tracker->storedOtherwise = ['labels' => []];

        self::assertSame([1, 1], [$this->file('widget', 'set-a'), $this->file('widget', 'set-a')]);
        self::assertCount(1, $this->tracker->filed());
    }

    public function testASearchThatFailsFilesNothing(): void
    {
        $this->tracker->listed = '{}';

        try {
            $this->file('widget', 'set-a');
            self::fail('A listing that is no list must fail the filing.');
        } catch (ForgeReadFailed) {
        }

        self::assertSame([], $this->tracker->filed());
    }

    public function testOnlyAnIssueGitHubAnswersAsClosedReadsAsClosed(): void
    {
        $this->file('widget', 'set-a');
        self::assertFalse($this->blockers()->isClosed('widget', 1));

        $this->tracker->changed(0, ['state' => 'closed']);

        self::assertTrue($this->blockers()->isClosed('widget', 1));
    }

    public function testAnOpenIssueWhoseMarkerAPersonRemovedIsNotClosed(): void
    {
        $this->file('widget', 'set-a');
        $this->tracker->changed(0, ['body' => 'Rewritten by a person.']);

        self::assertFalse($this->blockers()->isClosed('widget', 1));
    }

    #[DataProvider('answersOfAnIssueThatLeft')]
    public function testAnIssueThatLeftTheRepositoryReadsAsClosed(int $status): void
    {
        $this->tracker->answerToOneRead = $status;

        self::assertTrue($this->blockers()->isClosed('widget', 1));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function answersOfAnIssueThatLeft(): iterable
    {
        yield 'moved to another repository' => [301];
        yield 'not found' => [404];
        yield 'deleted' => [410];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('unreadableAnswers')]
    public function testAnUnreadableAnswerIsAFailedReadAndNeverAClosedIssue(?int $status, array $fields): void
    {
        $this->file('widget', 'set-a');
        $this->tracker->answerToOneRead = $status;
        $this->tracker->changed(0, $fields);

        $this->expectException(ForgeReadFailed::class);

        $this->blockers()->isClosed('widget', 1);
    }

    /**
     * @return iterable<string, array{?int, array<string, mixed>}>
     */
    public static function unreadableAnswers(): iterable
    {
        yield 'a server error' => [502, []];
        yield 'an unknown state' => [null, ['state' => 'locked']];
        yield 'another issue, closed' => [null, ['number' => 2, 'state' => 'closed']];
    }

    protected function setUp(): void
    {
        $this->tracker = new ScriptedIssueTracker();
    }

    private function file(string $project, string $set, ?int $recorded = null): int
    {
        return $this->blockers()->fileOnce($project, new AdvisoryBlocker($set, 'Update twig/twig', 'Advisories.'), $recorded);
    }

    private function blockers(): GitHubAdvisoryBlockers
    {
        $repositories = new WatchedRepositories(['widget' => ['github' => 'acme/widget'], 'gadget' => ['github' => 'acme/widget']]);

        return new GitHubAdvisoryBlockers(new MarkedIssues($this->tracker->calls(), new GitHubMoments(), ScriptedIssueTracker::own(), new NullLogger()), $repositories);
    }
}
