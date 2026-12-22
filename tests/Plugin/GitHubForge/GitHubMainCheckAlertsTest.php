<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMainCheckAlerts;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\ThisApp;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubMainCheckAlerts::class)]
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
        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'));

        self::assertSame(1, $issue);
        self::assertSame([[self::TITLE, "Run 31 took 17m 01s.\n\n".self::markerOf('widget')]], $this->titlesAndBodies());
        self::assertSame([['name' => self::LABEL]], $this->tracker->filed()[0]['labels'] ?? null);
    }

    public function testASecondSlowRunUpdatesTheSameIssue(): void
    {
        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'));

        $issue = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'));

        self::assertSame(1, $issue);
        self::assertSame([[self::TITLE, "Run 32 took 17m 01s.\n\n".self::markerOf('widget')]], $this->titlesAndBodies());
        self::assertContains('PATCH https://api.github.com/repos/acme/widget/issues/1', $this->tracker->requests);
    }

    public function testAPersonsIssueThatCarriesTheMarkerIsNotUpdated(): void
    {
        $this->tracker->labelledByPerson('Copied '.self::markerOf('widget'), self::LABEL);

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'));

        self::assertSame([2, 'Copied '.self::markerOf('widget')], [$issue, $this->tracker->issues[0]['body']]);
    }

    public function testAPullRequestOfThisAppThatCarriesTheMarkerIsNotUpdated(): void
    {
        $this->tracker->issues[] = [...$this->ofThisApp('A pull request', self::markerOf('widget')), 'pull_request' => ['url' => 'https://api.github.com/x']];

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'));

        self::assertSame([2, 'A pull request'], [$issue, $this->tracker->issues[0]['title']]);
    }

    public function testAClosedAlertIsLeftClosedAndANewIssueIsFiled(): void
    {
        $this->tracker->issues[] = [...$this->ofThisApp(self::TITLE, 'Old '.self::markerOf('widget')), 'state' => 'closed'];

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'));

        self::assertSame([2, 'Old '.self::markerOf('widget')], [$issue, $this->tracker->issues[0]['body']]);
    }

    public function testTheAlertOfAnotherProjectInTheSameRepositoryIsNotUpdated(): void
    {
        $this->alerts()->publish('gadget', $this->alert('Gadget run 9 took 18m 00s.'));

        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'));

        self::assertSame([2, "Gadget run 9 took 18m 00s.\n\n".self::markerOf('gadget')], [$issue, $this->tracker->issues[0]['body']]);
    }

    public function testACreateWhoseAnswerWasLostIsFoundAndUpdatedOnTheRetryWithoutASecondCreate(): void
    {
        $this->tracker->answerToAStoredCreate = 502;

        try {
            $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'));
            self::fail('A create answered with 502 must fail.');
        } catch (ForgeWriteFailed) {
        }

        $this->tracker->answerToAStoredCreate = null;
        $issue = $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'));

        self::assertSame([1, 1], [$issue, count($this->tracker->filed())]);
    }

    public function testIssuesThatCannotBeReadFileNothing(): void
    {
        $this->tracker->refusal = 500;

        try {
            $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'));
            self::fail('A failed listing must fail the publication.');
        } catch (ForgeReadFailed) {
        }

        self::assertSame([], array_filter($this->tracker->requests, static fn (string $request): bool => !str_starts_with($request, 'GET ')));
    }

    // Forced, because repetition would not reliably close an earlier issue between the two page reads, the order that moves the alert onto the page already read.
    public function testAnIssueClosedBetweenTwoPagesDoesNotHideTheStandingAlert(): void
    {
        for ($number = 1; $number <= 100; ++$number) {
            $this->tracker->labelledByPerson('Unrelated.', self::LABEL);
        }

        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'));
        $this->tracker->afterAListing = function (): void {
            $this->tracker->issues[0]['state'] = 'closed';
        };

        $issue = $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'));

        self::assertSame([101, 1], [$issue, count($this->tracker->filed())]);
    }

    #[DataProvider('entriesThatCannotTellWhoseTheyAre')]
    public function testAListingWithAnEntryThatCannotTellWhoseItIsWritesNothing(string $listing): void
    {
        $this->tracker->listed = $listing;

        try {
            $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'));
            self::fail('An incomplete listing must fail the publication.');
        } catch (ForgeReadFailed) {
        }

        self::assertSame([], array_filter($this->tracker->requests, static fn (string $request): bool => !str_starts_with($request, 'GET ')));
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

        self::assertSame(1, $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.')));
        self::assertCount(1, $this->tracker->filed());
    }

    public function testAFullTenthPageWithoutANextPageEndsTheSearchAndFilesTheAlert(): void
    {
        for ($number = 1; $number <= 1000; ++$number) {
            $this->tracker->labelledByPerson('Unrelated.', self::LABEL);
        }

        self::assertSame(1001, $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.')));
    }

    public function testMoreLabelledIssuesThanTenPagesFileNothing(): void
    {
        for ($number = 1; $number <= 1001; ++$number) {
            $this->tracker->labelledByPerson('Unrelated.', self::LABEL);
        }

        try {
            $this->alerts()->publish('widget', $this->alert('Run 31 took 17m 01s.'));
            self::fail('A search that cannot reach every open issue must fail.');
        } catch (ForgeReadFailed) {
        }

        self::assertSame([], $this->tracker->filed());
    }

    public function testAnUpdateGitHubDoesNotKeepFails(): void
    {
        $this->alerts()->publish('widget', $this->alert('Run 31 took 24m 35s.'));
        $this->tracker->storedOtherwise = ['body' => 'Emptied'];

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub did not keep the update of slow-check issue #1.'));

        $this->alerts()->publish('widget', $this->alert('Run 32 took 17m 01s.'));
    }

    protected function setUp(): void
    {
        $this->tracker = new ScriptedIssueTracker();
    }

    private function alerts(): GitHubMainCheckAlerts
    {
        return new GitHubMainCheckAlerts($this->tracker->calls(), new WatchedRepositories(['widget' => ['github' => 'acme/widget'], 'gadget' => ['github' => 'acme/widget']]), ScriptedIssueTracker::APP_ID);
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
