<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use Intakt\Plugin\GitHubForge\Contract\PartIssue;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\CreatedParts;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskParts;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\OwnIssues;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\ResponseInterface;

// The issues of acme/widget on GitHub: lists them a page at a time in the order they were created and keeps each create as an issue of the App, so a test sees what the owner would see.
final class ScriptedIssueTracker
{
    public const string APP_ID = '12345';
    public const string PROJECT = 'widget';
    private const string MOMENT = '2026-11-28T12:00:00Z';

    /** @var list<array<mixed>> */
    public array $issues = [];

    /** @var list<string> */
    public array $requests = [];

    public ?int $refusal = null;

    // Shorter than per_page asked for in a test of the Link header, because GitHub may serve a short page and still have more.
    public int $served = 100;

    // Answered after the issue is kept, because GitHub can create an issue and still answer 502.
    public ?int $answerToAStoredCreate = null;

    // Run once an issue is kept and before its answer, so a test can kill the worker in between.
    public ?Closure $afterACreate = null;

    // Answered instead of keeping the issue, because GitHub stores nothing for a create it refuses or cannot serve.
    public ?int $answerToAnUnstoredCreate = null;

    // The connection drops while that answer's body is read, so the status is all the caller knows.
    public bool $bodyOfAnUnstoredCreateLost = false;

    // Sent with that answer, so a test can make it a rate limit.
    /** @var list<string> */
    public array $headersOfAnUnstoredCreate = [];

    // What GitHub stores other than what was sent, for a create GitHub does not keep as sent.
    /** @var array<string, mixed> */
    public array $storedOtherwise = [];

    // Answered as the listing, so a test can make GitHub list what is no issue.
    public ?string $listed = null;

    // Answered to a read of one issue, so a test can make GitHub say it moved, is gone or cannot be served.
    public ?int $answerToOneRead = null;

    // Run once a page is served, so a test can change the issues between two pages of one search.
    public ?Closure $afterAListing = null;

    // Kept across runs, because a later run reads what an earlier run's create kept there.
    public InMemoryLedger $ledger;

    private readonly LockFactory $locks;

    private readonly MockClock $changes;

    private ?LockInterface $held = null;

    public function __construct()
    {
        $this->changes = new MockClock(self::MOMENT);
        $this->locks = new LockFactory(new InMemoryStore());
        $this->ledger = new InMemoryLedger();
    }

    public function byPerson(string $body, bool $pullRequest = false): void
    {
        $issue = ['number' => count($this->issues) + 1, 'title' => 'By hand', 'body' => $body, 'state' => 'open', 'user' => ['login' => 'stranger', 'type' => 'User'], 'updated_at' => $this->nextMoment(), 'performed_via_github_app' => null];
        $this->issues[] = $pullRequest ? [...$issue, 'pull_request' => ['url' => 'https://api.github.com/x']] : $issue;
    }

    // Such as a part of a split, because the search by author lists every issue of this App.
    public function byThisApp(string $body): void
    {
        $this->byPerson($body);
        $this->issues[count($this->issues) - 1]['user'] = ['login' => RecordedTrust::OWN_IDENTITY, 'type' => 'Bot'];
    }

    // Stamped anew, because GitHub moves an issue's updated_at on every change of it, its labels and state included.
    /**
     * @param array<mixed> $fields
     */
    public function changed(int $index, array $fields): void
    {
        $this->issues[$index] = [...$this->issues[$index], ...$fields, 'updated_at' => $this->nextMoment()];
    }

    /**
     * @return list<array<mixed>>
     */
    public function filed(): array
    {
        return array_values(array_filter($this->issues, static fn (array $issue): bool => OwnIssues::isBy(RecordedTrust::OWN_IDENTITY, $issue)));
    }

    // Held by another run, so a test sees what a busy part does.
    public function holdTheLock(PartIssue $part): void
    {
        $subject = 'part-issue-'.hash('sha256', strlen(self::PROJECT).':'.self::PROJECT.$part->marker);
        $this->held = $this->locks->createLock($subject);
        $this->held->acquire();
    }

    public function parts(string $repository = 'acme/widget', string $project = self::PROJECT): GitHubTaskParts
    {
        return new GitHubTaskParts($this->calls(), new WatchedRepositories([$project => ['github' => $repository]]), new CreatedParts($this->ledger, $this->locks), self::own());
    }

    // Over the App's recorded answer about itself, because its slug is what names the author of its issues.
    public static function own(): OwnIssues
    {
        return new OwnIssues(TrustChecks::wiring(new RecordedTrust(TrustChecks::clock())->client())->identities);
    }

    // With the permissions the configuration expects, so a test can make the installation differ from it and no token be handed out.
    public function calls(string $permissions = 'contents:write,pull_requests:write,workflows:write'): PartIssueCalls
    {
        $clock = new MockClock('2026-11-28 12:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt(self::APP_ID, AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings($permissions, 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new GitHubCalls(new MockHttpClient($this->answer(...), 'https://api.github.com'), $readings, $tokens);

        return new PartIssueCalls($calls, new CheckedInstallationTokens($readBack, $tokens), new NextLinks());
    }

    // A minute after the last change, so the order of the changes is the order of their updated_at.
    private function nextMoment(): string
    {
        $this->changes->sleep(60);

        return $this->changes->now()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @param array<mixed> $options
     */
    private function answer(string $method, string $url, array $options): ResponseInterface
    {
        $this->requests[] = $method.' '.$url;

        if (null !== $this->refusal) {
            return new MockResponse('{"message":"Refused"}', ['http_code' => $this->refusal]);
        }

        $one = $this->indexIn($url);

        if (null !== $one) {
            return $this->answerAbout($one, $method, $options);
        }

        if ('GET' === $method) {
            return $this->listing($url);
        }

        return $this->created($options);
    }

    private function indexIn(string $url): ?int
    {
        return 1 === preg_match('~/issues/(\d+)$~', (string) parse_url($url, PHP_URL_PATH), $matches) ? (int) $matches[1] - 1 : null;
    }

    // An edit keeps what GitHub would store otherwise too, so a test can make GitHub drop the marker on every write.
    /**
     * @param array<mixed> $options
     */
    private function answerAbout(int $index, string $method, array $options): ResponseInterface
    {
        if ('GET' === $method && null !== $this->answerToOneRead) {
            return new MockResponse('{"message":"Refused"}', ['http_code' => $this->answerToOneRead]);
        }

        if (!array_key_exists($index, $this->issues)) {
            return new MockResponse('{"message":"Not Found"}', ['http_code' => 404]);
        }

        if ('PATCH' === $method) {
            $body = $options['body'] ?? '';
            $this->changed($index, [...(array) json_decode(is_string($body) ? $body : '', true, flags: JSON_THROW_ON_ERROR), ...$this->storedOtherwise]);
        }

        return new MockResponse(json_encode($this->issues[$index], JSON_THROW_ON_ERROR), ['http_code' => 200]);
    }

    // Without the issues last updated before `since`, because GitHub leaves them out, and a search bound that is too late must miss a part here too.
    private function listing(string $url): ResponseInterface
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $page = is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1;
        $asked = $this->askedFor($query);
        $headers = $page * $this->served < count($asked) ? ['link: <https://api.github.com/repos/acme/widget/issues?page='.($page + 1).'>; rel="next"'] : [];
        $body = $this->listed ?? json_encode(array_slice($asked, ($page - 1) * $this->served, $this->served), JSON_THROW_ON_ERROR);

        if ($this->afterAListing instanceof Closure) {
            ($this->afterAListing)();
        }

        return new MockResponse($body, ['http_code' => 200, 'response_headers' => $headers]);
    }

    // Every filter GitHub applies, because a search by a label must miss an issue filed without it here too (#5813).
    /**
     * @param array<mixed> $query
     *
     * @return list<array<mixed>>
     */
    private function askedFor(array $query): array
    {
        $state = $query['state'] ?? 'open';
        $creator = $query['creator'] ?? null;
        $label = $query['labels'] ?? null;
        $since = $query['since'] ?? '';
        $asked = array_values(array_filter($this->issues, fn (array $issue): bool => ('all' === $state || $state === ($issue['state'] ?? 'open'))
            && (!is_string($creator) || OwnIssues::isBy($creator, $issue))
            && (null === $label || in_array($label, array_column((array) ($issue['labels'] ?? []), 'name'), true))
            && $this->updateOf($issue) > $since));

        if ('updated' === ($query['sort'] ?? null)) {
            usort($asked, fn (array $one, array $other): int => $this->updateOf($one) <=> $this->updateOf($other));
        }

        return $asked;
    }

    /**
     * @param array<mixed> $issue
     */
    private function updateOf(array $issue): string
    {
        $updated = $issue['updated_at'] ?? null;

        return is_string($updated) ? $updated : self::MOMENT;
    }

    /**
     * @param array<mixed> $options
     */
    private function created(array $options): ResponseInterface
    {
        if (null !== $this->answerToAnUnstoredCreate && $this->bodyOfAnUnstoredCreateLost) {
            return new MockResponse([new TransportException('connection dropped')], ['http_code' => $this->answerToAnUnstoredCreate]);
        }

        if (null !== $this->answerToAnUnstoredCreate) {
            return new MockResponse('{"message":"Refused"}', ['http_code' => $this->answerToAnUnstoredCreate, 'response_headers' => $this->headersOfAnUnstoredCreate]);
        }

        $body = $options['body'] ?? '';
        $payload = (array) json_decode(is_string($body) ? $body : '', true, flags: JSON_THROW_ON_ERROR);
        $labels = is_array($payload['labels'] ?? null) ? $payload['labels'] : [];
        // By the App's bot and with no App named, because GitHub answers an issue created with an installation token so (#5813).
        $stored = [...$payload, 'number' => count($this->issues) + 1, 'state' => 'open', 'labels' => array_map(static fn (mixed $label): array => ['name' => $label], $labels), 'user' => ['login' => RecordedTrust::OWN_IDENTITY, 'type' => 'Bot'], 'created_at' => self::MOMENT, 'updated_at' => $this->nextMoment(), 'performed_via_github_app' => null, ...$this->storedOtherwise];
        $this->issues[] = $stored;

        if ($this->afterACreate instanceof Closure) {
            ($this->afterACreate)();
        }

        if (null !== $this->answerToAStoredCreate) {
            return new MockResponse('{"message":"Bad Gateway"}', ['http_code' => $this->answerToAStoredCreate]);
        }

        return new MockResponse(json_encode($stored, JSON_THROW_ON_ERROR), ['http_code' => 201]);
    }
}
