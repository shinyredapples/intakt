<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\AdvisoryBlocker;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubAdvisoryBlockers;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\IssueMark;
use Intakt\Plugin\GitHubForge\Infrastructure\MarkedIssues;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubAdvisoryBlockers::class)]
#[CoversClass(MarkedIssues::class)]
#[CoversClass(IssueMark::class)]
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
        $this->tracker->changed(0, ['performed_via_github_app' => null]);

        self::assertSame(2, $this->file('widget', 'set-a'));
    }

    public function testTheRecordedIssueThatLostItsLabelIsStillFound(): void
    {
        $this->file('widget', 'set-a');
        $this->tracker->changed(0, ['labels' => []]);

        self::assertSame(1, $this->file('widget', 'set-a', 1));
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

    protected function setUp(): void
    {
        $this->tracker = new ScriptedIssueTracker();
    }

    private function file(string $project, string $set, ?int $recorded = null): int
    {
        $repositories = new WatchedRepositories(['widget' => ['github' => 'acme/widget'], 'gadget' => ['github' => 'acme/widget']]);

        return new GitHubAdvisoryBlockers(new MarkedIssues($this->tracker->calls(), new GitHubMoments(), ScriptedIssueTracker::APP_ID), $repositories)->fileOnce($project, new AdvisoryBlocker($set, 'Update twig/twig', 'Advisories.'), $recorded);
    }
}
