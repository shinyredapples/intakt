<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Domain\TaskIssue;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCommentEdits;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskCloses;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskComments;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\IssueReopenings;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\ResponseInterface;

// One issue of acme/widget on GitHub: lists its comments a page at a time and keeps each post as a comment of the App, so a test sees what the owner would see.
final class ScriptedIssue
{
    public const string APP_ID = '12345';
    public const string PROJECT = 'widget';
    public const int NUMBER = 7;
    private const string MOMENT = '2026-11-25T10:00:00Z';

    /** @var list<array<mixed>> */
    public array $comments = [];

    /** @var list<string> */
    public array $requests = [];

    public ?int $refusal = null;

    // What GitHub stores other than what was posted, for a post GitHub does not keep as sent.
    /** @var array<string, mixed> */
    public array $storedOtherwise = [];

    // Answered after the comment is kept, because GitHub can store a comment and still answer 502.
    public ?int $answerToAStoredPost = null;

    // Answered instead of keeping the comment, because GitHub can refuse a write while it still answers reads.
    public ?int $postRefusal = null;

    // From the first post on, because a request whose answer is lost and an issue nobody can read leave open whether the owner was asked.
    public ?int $refusalAfterAPost = null;

    // By node id, because an edit in the second of the posting leaves both listed times equal and shows only in the GraphQL answer.
    /** @var list<string> */
    public array $editedUnseen = [];

    public string $state = 'open';

    /** @var list<array<mixed>> */
    public array $changes = [];

    public ?int $closeRefusal = null;

    // The state GitHub answers a change with, when it is not the state it keeps.
    public ?string $answeredState = null;

    // By number, because a test makes one part open or transferred while every other is answered as closed in acme/widget.
    /** @var array<int, string> */
    public array $issueAnswers = [];

    // Oldest first, because GitHub lists an issue's events in that order.
    /** @var list<mixed> */
    public array $events = [];

    // Smaller than asked for in a test, because GitHub can answer a short page that still names a next one.
    public int $eventsPerPage = 100;

    // Answered instead of the events, because a test also needs an answer that is no listing.
    public ?string $eventsAnswer = null;

    // Answered with a redirect only to a request that follows none, because a request that follows it gets the closed issue it leads to.
    /** @var list<int> */
    public array $movedAway = [];

    // Run once, when the comments are first read, so a test can start an overlapping close at the moment between the read and the post.
    public ?Closure $whileCommentsAreRead = null;

    private ?LockFactory $locks = null;

    public static function task(): TaskIssue
    {
        return new TaskIssue(self::PROJECT, self::NUMBER);
    }

    public function byPerson(string $body, string $login = 'owner'): void
    {
        $this->comments[] = ['node_id' => 'IC_'.count($this->comments), 'body' => $body, 'user' => ['login' => $login, 'type' => 'User'], 'created_at' => self::MOMENT, 'updated_at' => self::MOMENT, 'performed_via_github_app' => null];
    }

    // An App acting with the owner's own token keeps the owner's login and `User` type; only the App's id on the comment tells it apart.
    public function byOwnerThroughAnApp(string $body, int $app): void
    {
        $this->comments[] = ['body' => $body, 'user' => ['login' => 'owner', 'type' => 'User'], 'created_at' => self::MOMENT, 'updated_at' => self::MOMENT, 'performed_via_github_app' => ['id' => $app]];
    }

    public function editedByOwner(string $body): void
    {
        $this->comments[] = ['body' => $body, 'user' => ['login' => 'owner', 'type' => 'User'], 'created_at' => self::MOMENT, 'updated_at' => '2026-11-25T10:05:00Z', 'performed_via_github_app' => null];
    }

    // Both the reason on the issue and the event, because GitHub says on the issue only that it was reopened and in the event when.
    public function reopenedAt(string $moment): void
    {
        $this->issueAnswers[self::NUMBER] = '{"number":7,"state":"open","state_reason":"reopened","repository_url":"https://api.github.com/repos/acme/widget"}';
        $this->events[] = ['event' => 'reopened', 'created_at' => $moment];
    }

    /**
     * @return list<string>
     */
    public function posted(): array
    {
        $own = array_filter($this->comments, static fn (array $comment): bool => null !== $comment['performed_via_github_app']);

        return array_values(array_map(static fn (array $comment): string => is_string($comment['body']) ? $comment['body'] : '', $own));
    }

    public function comments(): GitHubIssueComments
    {
        [$calls, $tokens] = $this->calls();

        return new GitHubIssueComments($calls, $tokens, $this->repositories(), self::APP_ID);
    }

    public function edits(): GitHubCommentEdits
    {
        return new GitHubCommentEdits(...$this->calls());
    }

    public function closes(): GitHubTaskCloses
    {
        [$calls, $tokens] = $this->calls();

        // Shared by every close of this issue, because the runs of one host share their lock store.
        $this->locks ??= new LockFactory(new InMemoryStore());

        $partCalls = new PartIssueCalls($calls, $tokens, new NextLinks());

        return new GitHubTaskCloses(new GitHubTaskComments($this->comments()), $partCalls, $this->repositories(), $this->locks, new IssueReopenings($partCalls, new GitHubMoments()));
    }

    public function reopenings(): IssueReopenings
    {
        [$calls, $tokens] = $this->calls();

        return new IssueReopenings(new PartIssueCalls($calls, $tokens, new NextLinks()), new GitHubMoments());
    }

    // Public, because an install's own adapters ask one client for everything and a test hands on what is about this issue.
    /**
     * @param array<mixed> $options
     */
    public function answer(string $method, string $url, array $options): ResponseInterface
    {
        $this->requests[] = $method.' '.$url;
        if (null !== $this->refusal) {
            return new MockResponse('{"message":"Refused"}', ['http_code' => $this->refusal]);
        }

        $body = $options['body'] ?? '';
        $payload = is_string($body) && '' !== $body ? (array) json_decode($body, true, flags: JSON_THROW_ON_ERROR) : [];
        if (str_ends_with($url, '/graphql')) {
            return $this->editsOf((array) ($payload['variables'] ?? []));
        }

        if ('PATCH' === $method) {
            return $this->changed($options);
        }

        if ('GET' === $method) {
            return $this->read($url, 0 === ($options['max_redirects'] ?? null));
        }

        $this->refusal = $this->refusalAfterAPost;
        if (null !== $this->postRefusal) {
            return new MockResponse('{"message":"Refused"}', ['http_code' => $this->postRefusal]);
        }

        // Stamped with the App's id, because GitHub stamps a comment posted with an installation token so.
        $stored = [...$payload, 'user' => ['login' => 'intakt[bot]', 'type' => 'Bot'], 'created_at' => self::MOMENT, 'updated_at' => self::MOMENT, 'performed_via_github_app' => ['id' => (int) self::APP_ID], ...$this->storedOtherwise];
        $this->comments[] = $stored;
        if (null !== $this->answerToAStoredPost) {
            return new MockResponse('{"message":"Bad Gateway"}', ['http_code' => $this->answerToAStoredPost]);
        }

        return new MockResponse(json_encode($stored, JSON_THROW_ON_ERROR), ['http_code' => 201]);
    }

    /**
     * @return array{GitHubCalls, CheckedInstallationTokens}
     */
    private function calls(): array
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt(self::APP_ID, AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());

        return [new GitHubCalls(new MockHttpClient($this->answer(...), 'https://api.github.com'), $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens)];
    }

    private function repositories(): WatchedRepositories
    {
        return new WatchedRepositories([self::PROJECT => ['github' => 'acme/widget']]);
    }

    /**
     * @param array<mixed> $variables
     */
    private function editsOf(array $variables): ResponseInterface
    {
        $nodes = array_map(fn (mixed $id): array => ['id' => $id, 'lastEditedAt' => in_array($id, $this->editedUnseen, true) ? self::MOMENT : null, 'includesCreatedEdit' => false], (array) ($variables['ids'] ?? []));

        return new MockResponse(json_encode(['data' => ['nodes' => $nodes]], JSON_THROW_ON_ERROR), ['http_code' => 200]);
    }

    /**
     * @param array<mixed> $options
     */
    private function changed(array $options): ResponseInterface
    {
        if (null !== $this->closeRefusal) {
            return new MockResponse('{"message":"Refused"}', ['http_code' => $this->closeRefusal]);
        }

        $body = $options['body'] ?? '';
        $this->changes[] = (array) json_decode(is_string($body) ? $body : '', true, flags: JSON_THROW_ON_ERROR);
        $this->state = 'closed';
        // Listed, because GitHub records a close it made as an event of the issue.
        $this->events[] = ['event' => 'closed', 'created_at' => self::MOMENT];

        return new MockResponse(json_encode(['number' => self::NUMBER, 'state' => $this->answeredState ?? $this->state], JSON_THROW_ON_ERROR), ['http_code' => 200]);
    }

    private function read(string $url, bool $inPlace): ResponseInterface
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $page = is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1;
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (str_ends_with($path, '/events')) {
            return $this->eventPage($path, $page);
        }

        if (1 === preg_match('#/issues/(\d+)$#', $path, $issue)) {
            if ($inPlace && in_array((int) $issue[1], $this->movedAway, true)) {
                return new MockResponse('', ['http_code' => 301, 'response_headers' => ['Location' => 'https://api.github.com/repositories/99/issues/'.$issue[1]]]);
            }

            return new MockResponse($this->issueAnswers[(int) $issue[1]] ?? json_encode(['number' => (int) $issue[1], 'state' => 'closed', 'repository_url' => 'https://api.github.com/repos/acme/widget'], JSON_THROW_ON_ERROR), ['http_code' => 200]);
        }

        $overlapping = $this->whileCommentsAreRead;
        $this->whileCommentsAreRead = null;
        if ($overlapping instanceof Closure) {
            $overlapping();
        }

        return new MockResponse(json_encode(array_slice($this->comments, ($page - 1) * 100, 100), JSON_THROW_ON_ERROR), ['http_code' => 200]);
    }

    // With a `Link` to the next page while events remain, because GitHub names the next page so.
    private function eventPage(string $path, int $page): ResponseInterface
    {
        $remain = count($this->events) > $page * $this->eventsPerPage;
        $headers = $remain && null === $this->eventsAnswer ? ['Link: <https://api.github.com'.$path.'?per_page=100&page='.($page + 1).'>; rel="next"'] : [];

        return new MockResponse($this->eventsAnswer ?? json_encode(array_slice($this->events, ($page - 1) * $this->eventsPerPage, $this->eventsPerPage), JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => $headers]);
    }
}
