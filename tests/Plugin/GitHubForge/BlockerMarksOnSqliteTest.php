<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubBlockerLabelings;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubBlockerMarks;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubLabelWrites;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubOpenBlockers;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\ThisApp;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// The marking as the SQLite test install wires it, with GitHub scripted in the shape of the advisory case (#4870 the issue, #4871 and #4872 its pull requests), so both writes and the labels they leave are proven through the container.
#[CoversClass(GitHubBlockerMarks::class)]
#[CoversClass(GitHubLabelWrites::class)]
#[CoversClass(GitHubOpenBlockers::class)]
#[CoversClass(GitHubBlockerLabelings::class)]
#[UsesClass(ThisApp::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
final class BlockerMarksOnSqliteTest extends KernelTestCase
{
    private const array SETTINGS = [
        'GITHUB_APP_ID' => '12345',
        'GITHUB_APP_INSTALLATION_ID' => '678',
        'GITHUB_APP_PERMISSIONS' => 'contents:write,issues:write,pull_requests:write,workflows:write',
        'GITHUB_APP_REPOSITORIES' => 'acme/widget,acme/gadget',
    ];

    private const string PRIVATE_KEY = 'GITHUB_APP_PRIVATE_KEY';
    // The App id the settings name, so a mark it applied is Intakt's own.
    private const int APP = 12345;
    private const string PULL_4871 = 'https://github.com/acme/widget/pull/4871';
    private const string PULL_4872 = 'https://github.com/acme/widget/pull/4872';
    private const string MERGE_COMMIT = '4871999999999999999999999999999999999999';

    /** @var array<int, list<string>> */
    private array $labels = [];

    /** @var list<string> */
    private array $writes = [];

    /** @var array<int, int> */
    private array $failures = [];

    /** @var ?list<array<string, mixed>> */
    private ?array $listed = [];

    /** @var array<int, list<array<string, mixed>>|null> */
    private array $events = [];

    private bool $nextPage = false;

    /** @var array<string, mixed> */
    private array $blocker = [];

    /** @var list<string> */
    private array $reads = [];

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedEnv = [];

    public function testTheSuppliedAdvisoryIssueAndItsPullRequestAreMarkedAndNothingElseIsTouched(): void
    {
        $this->marks()->markBlocker('widget', 4870, new ChangeId(self::PULL_4871));

        self::assertSame([
            4870 => ['intakt', 'priority:high', 'blocker'],
            4871 => ['intakt', 'blocker'],
            4872 => ['intakt'],
            4873 => ['intakt', 'priority:low'],
        ], $this->labels);
        self::assertSame(['POST /repos/acme/widget/issues/4870/labels {"labels":["blocker"]}', 'POST /repos/acme/widget/issues/4871/labels {"labels":["blocker"]}'], $this->writes);
    }

    public function testARepeatAfterThePullRequestWriteFailedCompletesThePair(): void
    {
        $this->failures = [4871 => 502];
        $marks = $this->marks();

        try {
            $marks->markBlocker('widget', 4870, new ChangeId(self::PULL_4871));
            self::fail('The pull request write was scripted to fail.');
        } catch (ForgeWriteFailed $failed) {
            self::assertSame('GitHub answered 502 to a write.', $failed->getMessage());
            self::assertSame([['intakt', 'priority:high', 'blocker'], ['intakt']], [$this->labels[4870], $this->labels[4871]]);
        }

        $this->failures = [];
        $marks->markBlocker('widget', 4870, new ChangeId(self::PULL_4871));

        self::assertSame([['intakt', 'priority:high', 'blocker'], ['intakt', 'blocker'], ['intakt']], [$this->labels[4870], $this->labels[4871], $this->labels[4872]]);
    }

    public function testAFailedIssueWriteLeavesThePullRequestUnwritten(): void
    {
        $this->failures = [4870 => 403];

        try {
            $this->marks()->markBlocker('widget', 4870, new ChangeId(self::PULL_4871));
            self::fail('The issue write was scripted to fail.');
        } catch (ForgeWriteFailed $failed) {
            self::assertSame('GitHub answered 403 to a write.', $failed->getMessage());
        }

        self::assertSame(['POST /repos/acme/widget/issues/4870/labels {"labels":["blocker"]}'], $this->writes);
        self::assertSame([['intakt', 'priority:high'], ['intakt']], [$this->labels[4870], $this->labels[4871]]);
    }

    public function testAPullRequestOfAnotherRepositoryIsNotFoundBeforeEitherWrite(): void
    {
        $this->expectExceptionObject(ChangeNotFound::named(new ChangeId('https://github.com/acme/gadget/pull/4871')));

        try {
            $this->marks()->markBlocker('widget', 4870, new ChangeId('https://github.com/acme/gadget/pull/4871'));
        } finally {
            self::assertSame([], $this->writes);
        }
    }

    public function testAnIssueNumberBelowOneIsRefusedBeforeEitherWrite(): void
    {
        $this->expectExceptionObject(new ForgeWriteFailed('0 is no issue number.'));

        try {
            $this->marks()->markBlocker('widget', 0, new ChangeId(self::PULL_4871));
        } finally {
            self::assertSame([], $this->writes);
        }
    }

    public function testAnIssueThatIsThePullRequestItselfIsRefusedBeforeEitherWrite(): void
    {
        $this->expectExceptionObject(new ForgeWriteFailed('The blocker issue #4871 is its own pull request.'));

        try {
            $this->marks()->markBlocker('widget', 4871, new ChangeId(self::PULL_4871));
        } finally {
            self::assertSame([], $this->writes);
        }
    }

    public function testAProjectWithoutAGitHubRepositoryIsRefusedBeforeEitherWrite(): void
    {
        $this->expectExceptionObject(new ForgeWriteFailed('Project "gizmo" has no GitHub repository in its watch section.'));

        try {
            $this->marks()->markBlocker('gizmo', 4870, new ChangeId(self::PULL_4871));
        } finally {
            self::assertSame([], $this->writes);
        }
    }

    public function testAnotherOpenPullRequestMarkedBlockerIsAnOpenBlocker(): void
    {
        $this->listed = [$this->markedIssue(4870), $this->marked(4871)];

        self::assertSame(self::PULL_4871, $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872))?->value);
        self::assertSame(['GET /repos/acme/widget/issues?state=open&labels=blocker&per_page=100'], $this->reads);
    }

    public function testAPullRequestsOwnMarkIsNoOpenBlockerBesidesIt(): void
    {
        $this->listed = [$this->markedIssue(4870), $this->marked(4871)];

        self::assertNull($this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4871))?->value);
    }

    public function testAnIssueMarkedWithoutItsPullRequestIsNoOpenBlocker(): void
    {
        $this->listed = [$this->markedIssue(4870)];

        self::assertNull($this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872))?->value);
    }

    public function testListedPullRequestsThatAreClosedOrUnmarkedAreNoOpenBlockers(): void
    {
        $this->listed = [[...$this->marked(4871), 'state' => 'closed'], [...$this->marked(4873), 'labels' => [['name' => 'intakt']]]];

        self::assertNull($this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872))?->value);
    }

    public function testEveryListedBlockerCountsBesidesAPullRequestOfAnotherRepository(): void
    {
        $this->listed = [$this->marked(4871)];

        self::assertSame(self::PULL_4871, $this->marks()->openBlockerBesides('widget', new ChangeId('https://github.com/acme/gadget/pull/4871'))?->value);
    }

    public function testAMarkAPersonAppliedIsNoOpenBlocker(): void
    {
        $this->listed = [$this->marked(4871)];
        $this->events = [4871 => [$this->labeled(null)]];

        self::assertNull($this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872))?->value);
    }

    public function testAMarkAnotherAppAppliedIsNoOpenBlocker(): void
    {
        $this->listed = [$this->marked(4871)];
        $this->events = [4871 => [$this->labeled(999)]];

        self::assertNull($this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872))?->value);
    }

    public function testAMarkAPersonAppliedAgainAfterIntaktsIsNoOpenBlocker(): void
    {
        $this->listed = [$this->marked(4871)];
        $this->events = [4871 => [$this->labeled(self::APP), ['event' => 'unlabeled', 'label' => ['name' => 'blocker']], $this->labeled(null), $this->labeled(self::APP, 'intakt')]];

        self::assertNull($this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872))?->value);
    }

    public function testAMarkIntaktAppliedAgainAfterAPersonsIsAnOpenBlocker(): void
    {
        $this->listed = [$this->marked(4871)];
        $this->events = [4871 => [$this->labeled(null), $this->labeled(self::APP)]];

        self::assertSame(self::PULL_4871, $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872))?->value);
    }

    public function testAMarkIntaktAppliedAndThenRemovedIsNoOpenBlocker(): void
    {
        $this->listed = [$this->marked(4871)];
        $this->events = [4871 => [$this->labeled(self::APP), ['event' => 'unlabeled', 'label' => ['name' => 'blocker']]]];

        self::assertNull($this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872))?->value);
    }

    public function testALabelingEventWithoutItsLabelFailsTheRead(): void
    {
        $this->listed = [$this->marked(4871)];
        $this->events = [4871 => [$this->labeled(self::APP), ['event' => 'unlabeled', 'label' => ['name' => 'blocker']], ['event' => 'labeled', 'performed_via_github_app' => null]]];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a labeling event without its label.'));

        (void) $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872));
    }

    public function testAnEventThatIsAJsonListAfterIntaktsMarkFailsTheRead(): void
    {
        $this->listed = [$this->marked(4871)];
        $this->events = [4871 => [$this->labeled(self::APP), []]];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed an event that is not an object with its kind.'));

        (void) $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872));
    }

    public function testAnEventWithoutItsKindAfterIntaktsMarkFailsTheRead(): void
    {
        $this->listed = [$this->marked(4871)];
        $this->events = [4871 => [$this->labeled(self::APP), ['label' => ['name' => 'blocker']]]];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed an event that is not an object with its kind.'));

        (void) $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872));
    }

    public function testAnEventOfAnotherKindAfterIntaktsMarkLeavesTheMarkInForce(): void
    {
        $this->listed = [$this->marked(4871)];
        $this->events = [4871 => [$this->labeled(self::APP), ['event' => 'referenced']]];

        self::assertSame(self::PULL_4871, $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872))?->value);
    }

    public function testAnUnreadableEventHistoryFailsTheRead(): void
    {
        $this->listed = [$this->marked(4871)];
        $this->events = [4871 => null];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered an event listing that is not a list.'));

        (void) $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872));
    }

    public function testAListingThatNamesANextPageFailsTheRead(): void
    {
        $this->listed = array_map($this->markedIssue(...), range(5001, 5100));
        $this->nextPage = true;

        try {
            $this->expectExceptionObject(new ForgeReadFailed('GitHub lists more open items marked blocker than one page of 100, more than this forge reads.'));

            (void) $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872));
        } finally {
            self::assertSame(['GET /repos/acme/widget/issues?state=open&labels=blocker&per_page=100'], $this->reads);
        }
    }

    // Decision 5 of #5167: a full page is a read failure even when it shows a counted blocker, because a failing read never holds a head.
    public function testAFullPageThatShowsACountedBlockerAndNamesANextPageFailsTheRead(): void
    {
        $this->listed = [$this->marked(4871), ...array_map($this->markedIssue(...), range(5001, 5099))];
        $this->events = [4871 => [$this->labeled(self::APP)]];
        $this->nextPage = true;

        $this->expectExceptionObject(new ForgeReadFailed('GitHub lists more open items marked blocker than one page of 100, more than this forge reads.'));

        (void) $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872));
    }

    // Decision 5 of #5167: a full page fails even when its `Link` header names no next page, because a failing read never holds a head.
    public function testAFullPageThatNamesNoNextPageFailsTheRead(): void
    {
        $this->listed = [$this->marked(4871), ...array_map($this->markedIssue(...), range(5001, 5099))];
        $this->events = [4871 => [$this->labeled(self::APP)]];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub lists more open items marked blocker than one page of 100, more than this forge reads.'));

        (void) $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872));
    }

    public function testAPageOneShortOfFullWithACountedBlockerIsRead(): void
    {
        $this->listed = [$this->marked(4871), ...array_map($this->markedIssue(...), range(5001, 5098))];
        $this->events = [4871 => [$this->labeled(self::APP)]];

        self::assertSame(self::PULL_4871, $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872))?->value);
    }

    public function testAListingThatIsAnObjectFailsTheRead(): void
    {
        $this->listed = null;

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered a listing of the open blocker marks that is not a list.'));

        (void) $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872));
    }

    public function testAListedMarkWithoutItsNumberFailsTheRead(): void
    {
        $this->listed = [[...$this->marked(4871), 'number' => 0]];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed an open blocker mark without its number.'));

        (void) $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872));
    }

    public function testAMalformedIssueBesideACountedBlockerFailsTheRead(): void
    {
        $this->listed = [[...$this->markedIssue(4870), 'number' => 0], $this->marked(4871)];
        $this->events = [4871 => [$this->labeled(self::APP)]];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed an open blocker mark without its number.'));

        (void) $this->marks()->openBlockerBesides('widget', new ChangeId(self::PULL_4872));
    }

    public function testAMergedBlockerGivesTheCommitItsMergePutOnMain(): void
    {
        $this->blocker = ['state' => 'closed', 'merged' => true, 'merge_commit_sha' => self::MERGE_COMMIT];

        self::assertSame(self::MERGE_COMMIT, $this->marks()->mergeCommitOf('widget', new ChangeId(self::PULL_4871))?->hash);
    }

    public function testABlockerClosedWithoutMergingGivesNoCommit(): void
    {
        $this->blocker = ['state' => 'closed', 'merged' => false, 'merge_commit_sha' => self::MERGE_COMMIT];

        self::assertNull($this->marks()->mergeCommitOf('widget', new ChangeId(self::PULL_4871)));
    }

    public function testAnOpenBlockerGivesNoCommit(): void
    {
        $this->blocker = ['state' => 'open', 'merged' => false, 'merge_commit_sha' => self::MERGE_COMMIT];

        self::assertNull($this->marks()->mergeCommitOf('widget', new ChangeId(self::PULL_4871)));
    }

    public function testAMergedBlockerWithoutAValidMergeCommitFailsTheRead(): void
    {
        $this->blocker = ['state' => 'closed', 'merged' => true, 'merge_commit_sha' => 'not-a-commit'];

        try {
            $this->marks()->mergeCommitOf('widget', new ChangeId(self::PULL_4871));
            self::fail('A merged blocker without a valid merge commit must fail the read.');
        } catch (ForgeReadFailed $failure) {
            self::assertSame('GitHub answered the read of merged pull request #4871 without a merge commit.', $failure->getMessage());
        }
    }

    public function testABlockerOfAnotherRepositoryIsNotFoundAndNotRead(): void
    {
        $this->blocker = ['state' => 'closed', 'merged' => true, 'merge_commit_sha' => self::MERGE_COMMIT];
        $marks = $this->marks();

        try {
            $marks->mergeCommitOf('widget', new ChangeId('https://github.com/acme/gadget/pull/4871'));
            self::fail('A pull request of another repository must not be read.');
        } catch (ChangeNotFound) {
            self::assertNotContains('pull 4871', $this->reads);
        }
    }

    protected function setUp(): void
    {
        $this->blocker = [];
        $this->listed = [];
        $this->events = [];
        $this->nextPage = false;
        $this->reads = [];
        $this->labels = [4870 => ['intakt', 'priority:high'], 4871 => ['intakt'], 4872 => ['intakt'], 4873 => ['intakt', 'priority:low']];
        $this->savedServer = [];
        $this->savedEnv = [];
        foreach ([...self::SETTINGS, self::PRIVATE_KEY => AppKey::generate()->private] as $name => $value) {
            if (array_key_exists($name, $_SERVER)) {
                $this->savedServer[$name] = $_SERVER[$name];
            }
            if (array_key_exists($name, $_ENV)) {
                $this->savedEnv[$name] = $_ENV[$name];
            }
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ([...array_keys(self::SETTINGS), self::PRIVATE_KEY] as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        $_SERVER = [...$_SERVER, ...$this->savedServer];
        $_ENV = [...$_ENV, ...$this->savedEnv];
        parent::tearDown();
    }

    private function marks(): BlockerMarks
    {
        self::bootKernel();
        $container = self::getContainer();
        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $trust = new RecordedTrust($clock);
        $github = new MockHttpClient(fn (string $method, string $url, array $options): ResponseInterface => $this->installation($url) ?? $this->labelWrite($method, $url, $options) ?? $this->openListing($method, $url) ?? $this->eventListing($url) ?? $this->blockerPull($method, $url) ?? $trust->answer($url, $options), 'https://api.github.com');
        $container->set('http_client', $github);
        $container->set('github.client', $github);
        $container->set(WatchedRepositories::class, new WatchedRepositories(['widget' => ['github' => 'acme/widget'], 'gizmo' => []]));
        $marks = $container->get('intakt.test.blocker_marks');
        self::assertInstanceOf(BlockerMarks::class, $marks);

        return $marks;
    }

    // Adding a label to an issue needs issues:write, which the shared installation fixture does not grant, and the read-back compares the granted set exactly.
    private function installation(string $url): ?MockResponse
    {
        $path = new Uri($url)->getPath();
        if (!str_starts_with($path, '/app/installations/') || str_ends_with($path, '/access_tokens')) {
            return null;
        }

        return new MockResponse((string) file_get_contents(__DIR__.'/Fixtures/installation_issues_write.json'));
    }

    /**
     * @param array<mixed> $options
     */
    private function labelWrite(string $method, string $url, array $options): ?ResponseInterface
    {
        $path = new Uri($url)->getPath();
        if (1 !== preg_match('#^/repos/acme/widget/issues/(\d+)/labels$#', $path, $issue)) {
            return null;
        }

        $body = is_string($options['body'] ?? null) ? $options['body'] : '';
        $this->writes[] = sprintf('%s %s %s', $method, $path, $body);

        return $this->labelsAdded((int) $issue[1], $body);
    }

    // Only the blocker #4871's own read, as GitHub answers it with the state the test scripted, so no other read can answer for it.
    private function blockerPull(string $method, string $url): ?MockResponse
    {
        if ('GET' !== $method || '/repos/acme/widget/pulls/4871' !== new Uri($url)->getPath()) {
            return null;
        }
        $this->reads[] = 'pull 4871';

        return new MockResponse(json_encode(['number' => 4871, ...$this->blocker], JSON_THROW_ON_ERROR));
    }

    private function labelsAdded(int $number, string $body): MockResponse
    {
        $current = $this->labels[$number] ?? throw new LogicException('No scripted issue #'.$number);
        if (array_key_exists($number, $this->failures)) {
            return new MockResponse('{"message":"Server Error"}', ['http_code' => $this->failures[$number]]);
        }

        $added = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $names = is_array($added) && is_array($added['labels'] ?? null) ? array_filter($added['labels'], is_string(...)) : [];
        $this->labels[$number] = array_values(array_unique([...$current, ...$names]));

        return new MockResponse(json_encode(array_map(static fn (string $name): array => ['name' => $name], $this->labels[$number]), JSON_THROW_ON_ERROR));
    }

    private function openListing(string $method, string $url): ?MockResponse
    {
        $address = new Uri($url);
        if ('/repos/acme/widget/issues' !== $address->getPath()) {
            return null;
        }

        $this->reads[] = sprintf('%s %s?%s', $method, $address->getPath(), $address->getQuery());
        $next = '<https://api.github.com/repos/acme/widget/issues?state=open&labels=blocker&per_page=100&page=2>; rel="next"';

        return new MockResponse(null === $this->listed ? '{"message":"not a list"}' : json_encode($this->listed, JSON_THROW_ON_ERROR), $this->nextPage ? ['response_headers' => ['Link' => $next]] : []);
    }

    private function eventListing(string $url): ?MockResponse
    {
        if (1 !== preg_match('#^/repos/acme/widget/issues/(\d+)/events$#', new Uri($url)->getPath(), $issue)) {
            return null;
        }

        $events = array_key_exists((int) $issue[1], $this->events) ? $this->events[(int) $issue[1]] : [$this->labeled(self::APP)];

        return new MockResponse(null === $events ? '{"message":"not a list"}' : json_encode($events, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function labeled(?int $app, string $label = 'blocker'): array
    {
        return ['event' => 'labeled', 'label' => ['name' => $label], 'performed_via_github_app' => null === $app ? null : ['id' => $app]];
    }

    /**
     * @return array<string, mixed>
     */
    private function markedIssue(int $number): array
    {
        return ['number' => $number, 'state' => 'open', 'labels' => [['name' => 'intakt'], ['name' => 'blocker']]];
    }

    /**
     * @return array<string, mixed>
     */
    private function marked(int $number): array
    {
        return [...$this->markedIssue($number), 'pull_request' => ['url' => 'https://api.github.com/repos/acme/widget/pulls/'.$number]];
    }
}
