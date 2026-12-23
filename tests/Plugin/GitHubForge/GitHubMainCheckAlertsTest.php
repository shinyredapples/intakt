<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMainCheckAlerts;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\MarkedIssues;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\ThisApp;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubMainCheckAlerts::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(MarkedIssues::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(ThisApp::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(MainCheckAlert::class)]
final class GitHubMainCheckAlertsTest extends TestCase
{
    private const string TITLE = 'CI: the check on main runs over 17 minutes';
    private const string LABEL = 'intakt:slow-main-check';

    private ScriptedIssueTracker $tracker;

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

        self::assertSame([2, 1], [$issue, count($this->tracker->filed())]);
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
        $this->tracker->issues[] = ['number' => 1, 'state' => 'open', 'performed_via_github_app' => null];

        $this->assertNothingIsFiled(1);
    }

    public function testAPersonsIssueThatCarriesTheMarkerIsNotUpdated(): void
    {
        $this->tracker->labelledByPerson('Copied '.self::markerOf('widget'), self::LABEL);

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null);

        self::assertSame([2, 'Copied '.self::markerOf('widget')], [$issue, $this->tracker->issues[0]['body']]);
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

        self::assertSame([1, 1], [$issue, count($this->tracker->filed())]);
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
            $this->tracker->labelledByPerson('Unrelated.', self::LABEL);
        }

        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);
        $this->tracker->afterAListing = function (): void {
            $this->tracker->changed(0, ['state' => 'closed']);
        };

        $issue = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), null);

        self::assertSame([101, 1], [$issue, count($this->tracker->filed())]);
    }

    // Forced for the same reason: an unrelated issue leaves the label's list between the two reads, so everything behind it moves up a place.
    public function testAnIssueThatLosesTheLabelBetweenTwoReadsDoesNotHideTheStandingAlert(): void
    {
        for ($number = 1; $number <= 100; ++$number) {
            $this->tracker->labelledByPerson('Unrelated.', self::LABEL);
        }

        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);
        $this->tracker->afterAListing = function (): void {
            $this->tracker->changed(0, ['labels' => []]);
        };

        $issue = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), null);

        self::assertSame([101, 1], [$issue, count($this->tracker->filed())]);
    }

    public function testAnAlertUpdatedInTheSameSecondAsTheLastIssueOfAReadIsFoundByTheNextRead(): void
    {
        for ($number = 1; $number <= 100; ++$number) {
            $this->tracker->labelledByPerson('Unrelated.', self::LABEL);
        }

        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'), null);
        $this->tracker->issues[100]['updated_at'] = $this->tracker->issues[99]['updated_at'];

        $issue = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'), null);

        self::assertSame([101, 1], [$issue, count($this->tracker->filed())]);
    }

    public function testMoreIssuesUpdatedInOneSecondThanAReadHoldsFileNothing(): void
    {
        for ($number = 1; $number <= 101; ++$number) {
            $this->tracker->labelledByPerson('Unrelated.', self::LABEL);
            $this->tracker->issues[$number - 1]['updated_at'] = '2026-11-28T12:00:00Z';
        }

        $this->assertNothingIsFiled();
    }

    public function testAReadWithMoreToComeWhoseLastIssueHasNoUpdateMomentFilesNothing(): void
    {
        for ($number = 1; $number <= 101; ++$number) {
            $this->tracker->labelledByPerson('Unrelated.', self::LABEL);
        }

        $this->tracker->listed = '[{"number":1,"state":"open","body":null,"performed_via_github_app":null}]';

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
        yield 'no number' => ['[{"state":"open","body":null,"performed_via_github_app":null}]'];
        yield 'number zero' => ['[{"number":0,"state":"open","body":null,"performed_via_github_app":null}]'];
        yield 'no state' => ['[{"number":1,"body":null,"performed_via_github_app":null}]'];
        yield 'an unknown state' => ['[{"number":1,"state":"gone","body":null,"performed_via_github_app":null}]'];
        yield 'no body' => ['[{"number":1,"state":"open","performed_via_github_app":null}]'];
        yield 'a body that is no text' => ['[{"number":1,"state":"open","body":7,"performed_via_github_app":null}]'];
        yield 'no App field' => ['[{"number":1,"state":"open","body":null}]'];
        yield 'an App without its id' => ['[{"number":1,"state":"open","body":null,"performed_via_github_app":{}}]'];
    }

    public function testAnIssueWithoutABodyOrAnAppIsAPersonsAndDoesNotStopTheFiling(): void
    {
        $this->tracker->listed = '[{"number":1,"state":"open","body":null,"performed_via_github_app":null}]';

        self::assertSame(1, $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null));
        self::assertCount(1, $this->tracker->filed());
    }

    // 991 and not 1000, because each read after the first lists the last issue of the one before again.
    public function testAFullTenthReadWithNothingBehindItEndsTheSearchAndFilesTheAlert(): void
    {
        for ($number = 1; $number <= 991; ++$number) {
            $this->tracker->labelledByPerson('Unrelated.', self::LABEL);
        }

        self::assertSame(992, $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), null));
    }

    public function testMoreLabelledIssuesThanTenReadsHoldFileNothing(): void
    {
        for ($number = 1; $number <= 992; ++$number) {
            $this->tracker->labelledByPerson('Unrelated.', self::LABEL);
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
    }

    private function assertNothingIsFiled(?int $recorded = null): void
    {
        try {
            $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'), $recorded);
            self::fail('A lookup that cannot tell whether an alert stands must fail.');
        } catch (ForgeReadFailed) {
        }

        self::assertSame([], $this->tracker->filed());
    }

    private function assertOnlyReadsWereSent(): void
    {
        self::assertSame([], array_filter($this->tracker->requests, static fn (string $request): bool => !str_starts_with($request, 'GET ')));
    }

    private function alerts(): GitHubMainCheckAlerts
    {
        $issues = new MarkedIssues($this->tracker->calls(), new GitHubMoments(), ScriptedIssueTracker::APP_ID);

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
        return ['number' => 1, 'title' => $title, 'body' => $body, 'state' => 'open', 'labels' => [['name' => self::LABEL]], 'performed_via_github_app' => ['id' => (int) ScriptedIssueTracker::APP_ID]];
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
