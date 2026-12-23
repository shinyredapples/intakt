<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMainCheckAlerts;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\MarkedIssues;
use Intakt\Plugin\GitHubForge\Infrastructure\OwnIssues;
use Intakt\Plugin\GitHubForge\Infrastructure\OwnMark;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\SteeringIdentities;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubMainCheckAlerts::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(MarkedIssues::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(OwnIssues::class)]
#[UsesClass(OwnMark::class)]
#[UsesClass(SteeringIdentities::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(MainCheckAlert::class)]
final class GitHubMainCheckAlertsTest extends TestCase
{
    private const string TITLE = 'CI: the check on main runs over 17 minutes';
    private const string LABEL = 'intakt:slow-main-check';

    private ScriptedIssueTracker $tracker;

    private RecordingLogger $logger;

    public function testAFirstSlowCheckFilesOneIssueThroughThisAppWithTheAlertAndTheProjectsMarker(): void
    {
        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);

        self::assertSame(1, $issue);
        self::assertSame([[self::TITLE, "Run 31 took 17m 01s.\n\n".self::markerOf('widget')]], $this->titlesAndBodies());
        self::assertSame([['name' => self::LABEL]], $this->tracker->filed()[0]['labels'] ?? null);
    }

    public function testASecondSlowRunUpdatesTheSameIssue(): void
    {
        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);

        $issue = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), null);

        self::assertSame(1, $issue);
        self::assertSame([[self::TITLE, "Run 32 took 17m 01s.\n\n".self::markerOf('widget')]], $this->titlesAndBodies());
        self::assertContains('PATCH https://api.github.com/repos/acme/widget/issues/1', $this->tracker->requests);
    }

    public function testAnAlertPutsAnotherProjectsReferenceInBackticksWhenFiledAndWhenUpdated(): void
    {
        $this->alerts()->publish('widget', $this->alert('Run 31 waited for symfony/symfony#68358.'), null);
        $filed = $this->titlesAndBodies();

        $this->alerts()->publish('widget', $this->alert('Run 32 waited for symfony/symfony#68358.'), 1);

        self::assertSame([[self::TITLE, "Run 31 waited for `symfony/symfony#68358`.\n\n".self::markerOf('widget')]], $filed);
        self::assertSame([[self::TITLE, "Run 32 waited for `symfony/symfony#68358`.\n\n".self::markerOf('widget')]], $this->titlesAndBodies());
    }

    // Without the label, because an installation without `issues:write` got such an answer, and each tick filed another issue (#5813).
    public function testAnAlertGitHubFiledWithoutTheLabelIsReportedAndTheNextSlowRunUpdatesIt(): void
    {
        $this->tracker->storedOtherwise = ['labels' => []];

        $first = $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);
        $second = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), $first);

        self::assertSame([1, 1, [[self::TITLE, "Run 32 took 17m 01s.\n\n".self::markerOf('widget')]]], [$first, $second, $this->titlesAndBodies()]);
        self::assertCount(1, $this->logger->lines);
        self::assertStringContainsString('without the label', $this->logger->lines[0]);
    }

    public function testAnUnlabelledAlertWhoseNumberWasNotRecordedIsFoundAndNotFiledAgain(): void
    {
        $this->tracker->storedOtherwise = ['labels' => []];
        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);

        self::assertSame([1, 1], [$issue, $this->creates()]);
    }

    public function testTheSearchAsksForThisAppsOpenIssuesAndForNoLabel(): void
    {
        $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);

        parse_str((string) parse_url($this->tracker->requests[0], PHP_URL_QUERY), $asked);
        self::assertSame(['state' => 'open', 'creator' => RecordedTrust::OWN_IDENTITY], array_intersect_key($asked, ['state' => 0, 'creator' => 0, 'labels' => 0]));
    }

    public function testAnAlertGitHubKeptWithoutItsMarkerIsReportedByItsNumber(): void
    {
        $this->tracker->storedOtherwise = ['body' => 'Emptied'];

        self::assertSame(1, $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null));
    }

    public function testTheRecordedAlertThatLostItsLabelIsUpdatedAndNoSecondIssueIsFiled(): void
    {
        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);
        $this->tracker->changed(0, ['labels' => []]);

        $issue = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), 1);

        self::assertSame([1, [[self::TITLE, "Run 32 took 17m 01s.\n\n".self::markerOf('widget')]]], [$issue, $this->titlesAndBodies()]);
    }

    public function testAClosedRecordedAlertIsLeftClosedAndANewIssueIsFiled(): void
    {
        $this->tracker->issues[] = [...$this->ofThisApp(self::TITLE, 'Old '.self::markerOf('widget')), 'state' => 'closed'];

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), 1);

        self::assertSame([2, 'Old '.self::markerOf('widget')], [$issue, $this->tracker->issues[0]['body']]);
    }

    public function testARecordedNumberThatIsAPersonsIssueIsNotUpdated(): void
    {
        $this->tracker->byPerson('Copied '.self::markerOf('widget'));

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), 1);

        self::assertSame([2, 'Copied '.self::markerOf('widget')], [$issue, $this->tracker->issues[0]['body']]);
    }

    #[DataProvider('answersForAnIssueThatIsNoLongerThere')]
    public function testARecordedIssueThatIsNoLongerThereIsReplacedByANewOne(int $status): void
    {
        $this->tracker->byPerson('Unrelated.');
        $this->tracker->answerToOneRead = $status;

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), 1);

        self::assertSame([2, 1], [$issue, $this->creates()]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function answersForAnIssueThatIsNoLongerThere(): iterable
    {
        yield 'moved to another repository' => [301];
        yield 'unknown' => [404];
        yield 'deleted' => [410];
    }

    public function testARecordedIssueThatCannotBeReadWritesNothing(): void
    {
        $this->tracker->byPerson('Unrelated.');
        $this->tracker->answerToOneRead = 500;

        $this->assertNothingIsFiled(1);
    }

    public function testARecordedIssueAnsweredWithoutWhatTellsWhoseItIsWritesNothing(): void
    {
        $this->tracker->issues[] = ['number' => 1, 'state' => 'open', 'user' => null];

        $this->assertNothingIsFiled(1);
    }

    public function testAPersonsIssueThatCarriesTheMarkerIsNotUpdated(): void
    {
        $this->tracker->byPerson('Copied '.self::markerOf('widget'));

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);

        self::assertSame([2, 'Copied '.self::markerOf('widget')], [$issue, $this->tracker->issues[0]['body']]);
    }

    public function testAnIssueOfThisAppThatQuotesTheMarkerInItsTextIsNotUpdated(): void
    {
        $quoting = 'A part that quotes '.self::markerOf('widget')." in its text.\n\n<!-- intakt:part task-sizing-abc 1 -->";
        $this->tracker->byThisApp($quoting);

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);

        self::assertSame([2, $quoting], [$issue, $this->tracker->issues[0]['body']]);
    }

    public function testTheRecordedAlertWithANoteBelowItsMarkerIsStillUpdated(): void
    {
        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);
        $this->tracker->changed(0, ['body' => 'Run 31. '.self::markerOf('widget')."\n\nLooking into it."]);

        self::assertSame([1, 1], [$this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), 1), $this->creates()]);
    }

    public function testAPullRequestOfThisAppThatCarriesTheMarkerIsNotUpdated(): void
    {
        $this->tracker->issues[] = [...$this->ofThisApp('A pull request', self::markerOf('widget')), 'pull_request' => ['url' => 'https://api.github.com/x']];

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);

        self::assertSame([2, 'A pull request'], [$issue, $this->tracker->issues[0]['title']]);
    }

    public function testAClosedAlertIsLeftClosedAndANewIssueIsFiled(): void
    {
        $this->tracker->issues[] = [...$this->ofThisApp(self::TITLE, 'Old '.self::markerOf('widget')), 'state' => 'closed'];

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);

        self::assertSame([2, 'Old '.self::markerOf('widget')], [$issue, $this->tracker->issues[0]['body']]);
    }

    public function testTheAlertOfAnotherProjectInTheSameRepositoryIsNotUpdated(): void
    {
        $this->alerts()->publish('gadget', $this->alert('Gadget run 9 took 18m 00s.'), null);

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);

        self::assertSame([2, "Gadget run 9 took 18m 00s.\n\n".self::markerOf('gadget')], [$issue, $this->tracker->issues[0]['body']]);
    }

    public function testACreateWhoseAnswerWasLostIsFoundAndUpdatedOnTheRetryWithoutASecondCreate(): void
    {
        $this->tracker->answerToAStoredCreate = 502;

        try {
            $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);
            self::fail('A create answered with 502 must fail.');
        } catch (ForgeWriteFailed) {
        }

        $this->tracker->answerToAStoredCreate = null;
        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);

        self::assertSame([1, 1], [$issue, $this->creates()]);
    }

    public function testIssuesThatCannotBeReadFileNothing(): void
    {
        $this->tracker->refusal = 500;

        try {
            $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);
            self::fail('A failed listing must fail the publication.');
        } catch (ForgeReadFailed) {
        }

        $this->assertOnlyReadsWereSent();
    }

    // Forced, because repetition would not reliably close an earlier issue between the two page reads, the order that moves the alert onto the page already read.
    public function testAnIssueClosedBetweenTwoPagesDoesNotHideTheStandingAlert(): void
    {
        for ($number = 1; $number <= 100; ++$number) {
            $this->tracker->byThisApp('Unrelated.');
        }

        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);
        $this->tracker->afterAListing = function (): void {
            $this->tracker->changed(0, ['state' => 'closed']);
        };

        $issue = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), null);

        self::assertSame([101, 1], [$issue, $this->creates()]);
    }

    public function testAnAlertUpdatedInTheSameSecondAsTheLastIssueOfAReadIsFoundByTheNextRead(): void
    {
        for ($number = 1; $number <= 100; ++$number) {
            $this->tracker->byThisApp('Unrelated.');
        }

        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);
        $this->tracker->issues[100]['updated_at'] = $this->tracker->issues[99]['updated_at'];

        $issue = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), null);

        self::assertSame([101, 1], [$issue, $this->creates()]);
    }

    public function testMoreIssuesUpdatedInOneSecondThanAReadHoldsFileNothing(): void
    {
        for ($number = 1; $number <= 101; ++$number) {
            $this->tracker->byThisApp('Unrelated.');
            $this->tracker->issues[$number - 1]['updated_at'] = '2026-11-28T12:00:00Z';
        }

        $this->assertNothingIsFiled();
    }

    public function testAReadWithMoreToComeWhoseLastIssueHasNoUpdateMomentFilesNothing(): void
    {
        for ($number = 1; $number <= 101; ++$number) {
            $this->tracker->byThisApp('Unrelated.');
        }

        $this->tracker->listed = '[{"number":1,"state":"open","body":null,"user":null}]';

        $this->assertNothingIsFiled();
    }

    #[DataProvider('entriesThatCannotTellWhoseTheyAre')]
    public function testAListingWithAnEntryThatCannotTellWhoseItIsWritesNothing(string $listing): void
    {
        $this->tracker->listed = $listing;

        try {
            $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);
            self::fail('An incomplete listing must fail the publication.');
        } catch (ForgeReadFailed) {
        }

        $this->assertOnlyReadsWereSent();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function entriesThatCannotTellWhoseTheyAre(): iterable
    {
        yield 'an empty object' => ['[{}]'];
        yield 'an empty list' => ['[[]]'];
        yield 'no number' => ['[{"state":"open","body":null,"user":null}]'];
        yield 'number zero' => ['[{"number":0,"state":"open","body":null,"user":null}]'];
        yield 'no state' => ['[{"number":1,"body":null,"user":null}]'];
        yield 'an unknown state' => ['[{"number":1,"state":"gone","body":null,"user":null}]'];
        yield 'no body' => ['[{"number":1,"state":"open","user":null}]'];
        yield 'a body that is no text' => ['[{"number":1,"state":"open","body":7,"user":null}]'];
        yield 'no author field' => ['[{"number":1,"state":"open","body":null}]'];
        yield 'an author without a login' => ['[{"number":1,"state":"open","body":null,"user":{}}]'];
    }

    public function testAnIssueWithoutABodyOrAnAuthorIsNotTheAlertAndDoesNotStopTheFiling(): void
    {
        $this->tracker->listed = '[{"number":1,"state":"open","body":null,"user":null}]';

        self::assertSame(1, $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null));
        self::assertSame(1, $this->creates());
    }

    // 991 and not 1000, because each read after the first lists the last issue of the one before again.
    public function testAFullTenthReadWithNothingBehindItEndsTheSearchAndFilesTheAlert(): void
    {
        for ($number = 1; $number <= 991; ++$number) {
            $this->tracker->byThisApp('Unrelated.');
        }

        self::assertSame(992, $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null));
    }

    public function testMoreOpenIssuesOfThisAppThanTenReadsHoldFileNothing(): void
    {
        for ($number = 1; $number <= 992; ++$number) {
            $this->tracker->byThisApp('Unrelated.');
        }

        $this->assertNothingIsFiled();
    }

    public function testAnUpdateGitHubDoesNotKeepFails(): void
    {
        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);
        $this->tracker->storedOtherwise = ['body' => 'Emptied'];

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub did not keep the update of slow-check issue #1.'));

        $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), null);
    }

    public function testAnAlertClosedDuringItsUpdateFailsAndTheNextPublicationFilesANewOpenIssue(): void
    {
        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);
        $this->tracker->storedOtherwise = ['state' => 'closed'];

        try {
            $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), 1);
            self::fail('An update of an alert that is closed must fail.');
        } catch (ForgeWriteFailed) {
        }

        $this->tracker->storedOtherwise = [];
        $issue = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), 1);

        self::assertSame([2, ['closed', 'open']], [$issue, array_column($this->tracker->filed(), 'state')]);
    }

    public function testAReadThatAnswersAnotherIssuesNumberWritesNothing(): void
    {
        $this->tracker->issues[] = [...$this->ofThisApp(self::TITLE, 'Old '.self::markerOf('widget')), 'number' => 2];

        try {
            $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), 1);
            self::fail('A read that answers another issue must fail the publication.');
        } catch (ForgeReadFailed) {
        }

        $this->assertOnlyReadsWereSent();
    }

    protected function setUp(): void
    {
        $this->tracker = new ScriptedIssueTracker();
        $this->logger = new RecordingLogger();
    }

    private function creates(): int
    {
        return count(array_filter($this->tracker->requests, static fn (string $request): bool => str_starts_with($request, 'POST ')));
    }

    private function assertNothingIsFiled(?int $recorded = null): void
    {
        try {
            $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), $recorded);
            self::fail('A lookup that cannot tell whether an alert stands must fail.');
        } catch (ForgeReadFailed) {
        }

        self::assertSame(0, $this->creates());
    }

    private function assertOnlyReadsWereSent(): void
    {
        self::assertSame([], array_filter($this->tracker->requests, static fn (string $request): bool => !str_starts_with($request, 'GET ')));
    }

    private function alerts(): GitHubMainCheckAlerts
    {
        $issues = new MarkedIssues($this->tracker->calls(), new GitHubMoments(), ScriptedIssueTracker::own(), $this->logger);

        return new GitHubMainCheckAlerts($this->tracker->calls(), new WatchedRepositories(['widget' => ['github' => 'acme/widget'], 'gadget' => ['github' => 'acme/widget']]), $issues);
    }

    private function alert(string $body): MainCheckAlert
    {
        return new MainCheckAlert(self::TITLE, $body);
    }

    /**
     * @return array<mixed>
     */
    private function ofThisApp(string $title, string $body): array
    {
        return ['number' => 1, 'title' => $title, 'body' => $body, 'state' => 'open', 'labels' => [['name' => self::LABEL]], 'user' => ['login' => RecordedTrust::OWN_IDENTITY, 'type' => 'Bot'], 'performed_via_github_app' => null];
    }

    private static function markerOf(string $project): string
    {
        return '<!-- intakt:slow-main-check:'.hash('sha256', $project).' -->';
    }

    /**
     * @return list<array{mixed, mixed}>
     */
    private function titlesAndBodies(): array
    {
        return array_map(static fn (array $issue): array => [$issue['title'] ?? null, $issue['body'] ?? null], $this->tracker->filed());
    }
}
