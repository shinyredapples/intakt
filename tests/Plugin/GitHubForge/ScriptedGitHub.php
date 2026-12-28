<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeOpener;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeReads;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiStartNudges;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubLandingReads;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPublishedAnswers;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPullRequestStates;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestOpenFindings;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestReads;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;
use Intakt\Plugin\GitHubForge\Infrastructure\SteeringIdentities;
use Intakt\Plugin\GitHubForge\Infrastructure\SteeringTrustCheck;
use Intakt\Plugin\GitHubForge\Infrastructure\StoredOpenFindingsWrites;
use Intakt\Plugin\GitHubForge\Infrastructure\TrustAnswers;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\ResponseInterface;

// Keeps each write with its decoded body and answers 201 unless a test refuses its path once, because a test must see every write the forge sent and in which order; lists the comments posted so far, so a retry can find its own.
final class ScriptedGitHub
{
    private const string APP_ID = '12345';

    /** @var list<array{string, array<mixed>}> */
    public array $writes = [];

    /** @var list<array<mixed>> */
    public array $openPulls = [];

    public bool $unreachable = false;

    // Answers the pull request look-up with a 429, because GitHub's pause must reach the opener's caller as a failed write.
    public bool $pullsRateLimited = false;

    // A raw body for the pull request look-up, because an answer that is no list must fail the look-up.
    public ?string $pullsAnswer = null;

    public int $createdNumber = 42;

    // The pull request one number's read answers with, its body changed by each PATCH of it, so a test reads back the text a publication left; null answers that read as before.
    /** @var ?array<string, mixed> */
    public ?array $pull = null;

    // Changes the pull request right after a PATCH of it, so a test can push or overwrite the text between a write and the read that confirms it.
    /** @var ?Closure(array<string, mixed>): array<string, mixed> */
    public ?Closure $afterPatch = null;

    // Runs during a read of the pull request, so a test can let time pass between the read and the write that follows it.
    /** @var ?Closure(): void */
    public ?Closure $duringPullRead = null;

    // Null refuses `/app`, because a retry must fail when it cannot check the author of an open pull request against the App.
    public ?string $appSlug = 'intakt';

    // The state every read of one pull request answers with beside its text, so a test can merge or close it between two steps.
    public string $pullState = 'open';

    public bool $pullMerged = false;

    // The head every read of one pull request names, so a test can push between two steps; null names none, as before.
    public ?string $pullHead = null;

    // What the forges it builds logged, so a test sees why a publication posted nothing.
    public readonly BufferingLogger $log;

    // Answers recorded by path, checked before every other read, so a test replays GitHub's own response bodies.
    /** @var array<string, string> */
    public array $recorded = [];

    // Listed on every head before the statuses its writes stored, so a test can stand a status there or fill the first pages with other contexts.
    /** @var list<array<string, string>> */
    public array $standingStatuses = [];

    // A raw body for every page of a head's combined status, because an unreadable answer must fail the read before a status write.
    public ?string $statusAnswer = null;

    // A raw body for one page of a head's combined status by page number, because an unreadable page after a matching one must still fail the read.
    /** @var array<int, string> */
    public array $statusPageAnswers = [];

    // Each write GitHub answered with success, as method and URL, because `$writes` keeps refused ones too and a test counts what the head shows.
    /** @var list<string> */
    public array $stored = [];

    /** @var list<array<mixed>> */
    private array $comments = [];

    // Only the latest status of each context per head, because GitHub's combined status lists no older one.
    /** @var array<string, array<string, array<mixed>>> */
    private array $statuses = [];

    /** @var array<string, int> */
    private array $refusals = [];

    // One for every stack it builds, so a test that lets time pass moves the token's expiry and the readings together.
    private readonly MockClock $clock;

    private ?MockHttpClient $identity = null;

    // Shared by every stack it builds too, so a test reads what an earlier delivery recorded.
    public readonly StoredOpenFindingsWrites $ownWrites;

    // Shared by every forge it builds, so a retry meets the lock an earlier delivery took, as the workers share one lock store.
    public function __construct(
        private readonly LockFactory $locks = new LockFactory(new InMemoryStore()),
        ?StoredOpenFindingsWrites $ownWrites = null,
    ) {
        $this->clock = new MockClock('2026-11-25 10:00:00 UTC');
        $this->log = new BufferingLogger();
        $this->ownWrites = $ownWrites ?? OpenFindingsWriteTable::inMemory($locks);
    }

    public function passTime(int $seconds): void
    {
        $this->clock->sleep($seconds);
    }

    // Every request of the last stack built to mint or read back the installation token, so a test sees when a token was minted again.
    public function identityRequests(): int
    {
        return $this->identity?->getRequestsCount() ?? 0;
    }

    // A comment the App posted before the test starts, for example by the previous release, so a delivery meets it as GitHub lists it.
    public function commentedBefore(string $body): void
    {
        $this->comments[] = ['body' => $body, 'performed_via_github_app' => ['id' => (int) self::APP_ID]];
    }

    public function refuseOnce(string $pathEnding, int $status): void
    {
        $this->refusals[$pathEnding] = $status;
    }

    public function forge(): GitHubForge
    {
        [$calls, $checked] = $this->stack();

        return new GitHubForges()->loggingVerdictsTo($this->log)->sharingLocks($this->locks)->recordingOwnWritesIn($this->ownWrites)->over($calls, $checked);
    }

    public function publishedAnswers(GitHubForges $forges = new GitHubForges()): GitHubPublishedAnswers
    {
        [$calls, $checked] = $this->stack();

        return $forges->answersOver($calls, $checked);
    }

    // The read the review start makes, over the same answers as the publication, so a test can merge the pull request between the two.
    public function pullRequestStates(string $project = 'alpha', string $repository = 'acme/widgets'): GitHubPullRequestStates
    {
        [$calls, $checked] = $this->stack();

        return new GitHubPullRequestStates(new GitHubCiStartNudges(new PartIssueCalls($calls, $checked, new NextLinks()), new WatchedRepositories([$project => ['github' => $repository]])), new GitHubMoments());
    }

    public function landingReads(string $repository = 'acme/widgets', string $maintainerSlug = ''): GitHubLandingReads
    {
        [$calls, $checked, $jwt] = $this->stack();

        return new GitHubLandingReads(new PartIssueCalls($calls, $checked, new NextLinks()), new WatchedRepositories(['alpha' => ['github' => $repository]]), new GitHubMoments(), new SteeringIdentities(new TrustAnswers($calls), $jwt, $maintainerSlug));
    }

    public function openFindings(): PullRequestOpenFindings
    {
        [$calls, $checked] = $this->stack();

        return new PullRequestOpenFindings($calls, $checked, $this->ownWrites);
    }

    // The forge's own read of the pull request text, so a test reads back what a publication left through the contract the rework input reads.
    public function changeTexts(): ChangeTexts
    {
        [$calls, $checked, $jwt] = $this->stack();

        return new GitHubChangeReads(new PullRequestReads($calls, $checked, new NextLinks()), new SteeringTrustCheck(new SteeringIdentities(new TrustAnswers($calls), $jwt, ''), new TrustAnswers($calls), $checked), new NullLogger());
    }

    public function opener(string $project = 'widgets', string $repository = 'acme/widgets'): GitHubChangeOpener
    {
        [$calls, $checked, $jwt] = $this->stack();

        return new GitHubChangeOpener($calls, $checked, new SecretScan(dirname(__DIR__, 3), 'gitleaks'), new WatchedRepositories([$project => ['github' => $repository]]), new SteeringIdentities(new TrustAnswers($calls), $jwt, ''));
    }

    /**
     * @return array{GitHubCalls, CheckedInstallationTokens, AppJwt}
     */
    private function stack(): array
    {
        $clock = $this->clock;
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $this->identity = $identity;
        $jwt = new AppJwt(self::APP_ID, AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $http = new MockHttpClient($this->answer(...), 'https://api.github.com');
        $calls = new GitHubCalls($http, $readings, $tokens);
        $checked = new CheckedInstallationTokens($readBack, $tokens);

        return [$calls, $checked, $jwt];
    }

    /**
     * @param array<mixed> $options
     */
    private function answer(string $method, string $url, array $options): ResponseInterface
    {
        if ($this->unreachable) {
            throw new TransportException('Connection refused for '.$url);
        }

        return 'GET' === $method ? $this->read($url) : $this->write($method, $url, $options);
    }

    private function read(string $url): ResponseInterface
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        if (isset($this->recorded[$path])) {
            return new MockResponse($this->recorded[$path], ['http_code' => 200]);
        }

        if ('/app' === $path) {
            return null === $this->appSlug ? new MockResponse('{"message":"Refused"}', ['http_code' => 401]) : new MockResponse(json_encode(['slug' => $this->appSlug], JSON_THROW_ON_ERROR), ['http_code' => 200]);
        }

        if (str_ends_with($path, '/pulls')) {
            return $this->pulls($url);
        }

        if (1 === preg_match('~/pulls/(\d+)$~', $path, $number)) {
            return $this->pullRead(['number' => (int) $number[1], 'state' => $this->pullState, 'merged' => $this->pullMerged, ...$this->pull ?? []]);
        }

        if (1 === preg_match('~/commits/([0-9a-f]{40})/status$~', $path, $head)) {
            return $this->combinedStatus($url, $head[1]);
        }

        return new MockResponse(json_encode(str_contains($url, 'page=1') ? $this->comments : [], JSON_THROW_ON_ERROR), ['http_code' => 200]);
    }

    private function pulls(string $url): ResponseInterface
    {
        return match (true) {
            $this->pullsRateLimited => new MockResponse('{"message":"Too many requests"}', ['http_code' => 429, 'response_headers' => ['retry-after' => '60']]),
            null !== $this->pullsAnswer => new MockResponse($this->pullsAnswer, ['http_code' => 200]),
            default => new MockResponse(json_encode($this->pageOfPulls($url), JSON_THROW_ON_ERROR), ['http_code' => 200]),
        };
    }

    // Paged as GitHub pages, because a look-up that takes a full first page as the whole listing misses a pull request listed on a later one.
    /**
     * @return list<array<mixed>>
     */
    private function pageOfPulls(string $url): array
    {
        [$size, $page] = $this->pageAskedIn($url);

        return array_slice($this->openPulls, ($page - 1) * $size, $size);
    }

    /**
     * @return array{int, int}
     */
    private function pageAskedIn(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return [max(1, (int) ($query['per_page'] ?? 30)), max(1, (int) ($query['page'] ?? 1))];
    }

    /**
     * @param array<string, mixed> $pull
     */
    private function pullRead(array $pull): ResponseInterface
    {
        if ($this->duringPullRead instanceof Closure) {
            ($this->duringPullRead)();
        }

        $pull += null === $this->pullHead ? [] : ['head' => ['sha' => $this->pullHead]];

        return new MockResponse(json_encode($pull, JSON_THROW_ON_ERROR), ['http_code' => 200]);
    }

    // Paged with a `Link` header as GitHub pages, because a read that stops after the first page misses a status listed on a later one. A stored status replaces a standing one of its context, as GitHub's combined status lists only the latest per context.
    private function combinedStatus(string $url, string $head): ResponseInterface
    {
        if (null !== $this->statusAnswer) {
            return new MockResponse($this->statusAnswer, ['http_code' => 200]);
        }

        [$size, $page] = $this->pageAskedIn($url);
        if (isset($this->statusPageAnswers[$page])) {
            return new MockResponse($this->statusPageAnswers[$page], ['http_code' => 200]);
        }

        $all = array_values([...array_column($this->standingStatuses, null, 'context'), ...($this->statuses[$head] ?? [])]);
        $next = count($all) > $page * $size ? ['link' => sprintf('<https://api.github.com/repos/acme/widgets/commits/%s/status?per_page=%d&page=%d>; rel="next"', $head, $size, $page + 1)] : [];

        return new MockResponse(json_encode(['state' => 'pending', 'sha' => $head, 'statuses' => array_slice($all, ($page - 1) * $size, $size)], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => $next]);
    }

    /**
     * @param array<mixed> $options
     */
    private function write(string $method, string $url, array $options): ResponseInterface
    {
        $body = $options['body'] ?? '';
        $payload = (array) json_decode(is_string($body) ? $body : '', true, flags: JSON_THROW_ON_ERROR);
        $this->writes[] = [$method.' '.$url, $payload];

        foreach ($this->refusals as $ending => $status) {
            if (str_ends_with($url, $ending)) {
                unset($this->refusals[$ending]);

                return $this->refused($status);
            }
        }

        $this->stored[] = $method.' '.$url;

        // Stamped with the App's id, because GitHub stamps a comment posted with an installation token so, and a retry counts only such a comment as its own.
        if (str_ends_with($url, '/comments')) {
            $this->comments[] = [...$payload, 'performed_via_github_app' => ['id' => (int) self::APP_ID]];
        }

        $this->keepStatus($url, $payload);

        if ('PATCH' === $method && isset($payload['body'])) {
            $this->patched($payload['body']);
        }

        return $this->created($method, $url);
    }

    // A 429 names its wait, because the client takes only such an answer as GitHub's rate limit.
    private function refused(int $status): ResponseInterface
    {
        return new MockResponse('{"message":"Refused"}', ['http_code' => $status, 'response_headers' => 429 === $status ? ['retry-after' => '60'] : []]);
    }

    /**
     * @param array<mixed> $payload
     */
    private function keepStatus(string $url, array $payload): void
    {
        if (1 === preg_match('~/statuses/([0-9a-f]{40})$~', $url, $head)) {
            $this->statuses[$head[1]][is_string($payload['context'] ?? null) ? $payload['context'] : ''] = $payload;
        }
    }

    private function patched(mixed $body): void
    {
        if (null === $this->pull) {
            return;
        }

        $this->pull['body'] = $body;
        $this->pull = $this->afterPatch instanceof Closure ? ($this->afterPatch)($this->pull) : $this->pull;
    }

    private function created(string $method, string $url): ResponseInterface
    {
        return match (true) {
            str_ends_with($url, '/pulls') => new MockResponse(json_encode(['number' => $this->createdNumber], JSON_THROW_ON_ERROR), ['http_code' => 201]),
            'PATCH' === $method => new MockResponse(json_encode(['number' => (int) basename($url)], JSON_THROW_ON_ERROR), ['http_code' => 200]),
            default => new MockResponse('{}', ['http_code' => 201]),
        };
    }
}
