<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerDecisionReads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Domain\OwnerSendBack;
use Intakt\Plugin\GitHubForge\Domain\PushApproval;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCommentEdits;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubHeadPushes;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubOwnerApprovals;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubOwnerReviews;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestReads;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\ResponseInterface;

// The comments, the reviews, the head branch and the branch's pushes of one pull request in the shapes GitHub answers them, paged as GitHub pages them, so a test reads the owner's decision through the real adapter.
final class RecordedOwnerDecisions
{
    public const string OWNER = 'acme-owner';
    public const string PUSHED_AT = '2026-11-25T08:00:00Z';

    private const int PAGE_SIZE = 100;

    /** @var list<mixed> */
    public array $comments = [];

    /** @var list<mixed> */
    public array $reviews = [];

    /** @var array<mixed> */
    public array $pushes;

    /** @var array<string, mixed> */
    public array $source;

    /** @var array<string, int> */
    public array $statuses = [];

    /** @var list<string> */
    public array $read = [];

    /** @var array<string, ?string> */
    private array $lastEdits = [];

    public function __construct(
        private readonly string $repository,
        private readonly int $number,
        private readonly string $head,
        private readonly string $project = 'alpha',
    ) {
        $this->source = ['ref' => 'feat/'.$number, 'sha' => $head, 'repo' => ['full_name' => $repository]];
        $this->pushes = [$this->push($head, self::PUSHED_AT)];
    }

    // Unedited and without an App, because only such a comment can count as the owner's approval (PushApproval).
    public function commented(string $author, string $body, string $at): void
    {
        $this->comments[] = ['node_id' => $this->nodeWith(null), 'user' => ['login' => $author, 'type' => 'User'], 'body' => $body, 'created_at' => $at, 'updated_at' => $at, 'performed_via_github_app' => null];
    }

    // The owner stays the author whoever made the edit, because GitHub's comment listing does not name the account that edited; an edit in the second of the posting leaves both listed times equal and shows only in the GraphQL answer.
    public function editedOwnerComment(string $body, string $postedAt, string $editedAt): void
    {
        $this->comments[] = ['node_id' => $this->nodeWith($editedAt), 'user' => ['login' => self::OWNER, 'type' => 'User'], 'body' => $body, 'created_at' => $postedAt, 'updated_at' => $editedAt, 'performed_via_github_app' => null];
    }

    /**
     * @param array<string, mixed> $other
     */
    public function reviewed(string $state, string $at, array $other = []): void
    {
        $this->reviews[] = $other + ['id' => count($this->reviews) + 1, 'user' => ['login' => self::OWNER, 'type' => 'User'], 'body' => '', 'state' => $state, 'commit_id' => $this->head, 'submitted_at' => $at];
    }

    /**
     * @return array<string, string>
     */
    public function push(string $after, string $at): array
    {
        return ['before' => str_repeat('0', 40), 'after' => $after, 'ref' => 'refs/heads/feat/'.$this->number, 'timestamp' => $at, 'activity_type' => 'push'];
    }

    // Built here, because the reader's own test and the test that follows its answers into the ledger must read them through the same wiring.
    public function reader(string $owner = self::OWNER): GitHubOwnerApprovals
    {
        $identity = new RecordedTrust(TrustChecks::clock());
        $wiring = TrustChecks::wiring(new MockHttpClient(fn (string $method, string $url, array $options): ResponseInterface => $this->answer((string) parse_url($url, PHP_URL_PATH), (string) parse_url($url, PHP_URL_QUERY), is_string($options['body'] ?? null) ? $options['body'] : '') ?? $identity->answer($url, $options), 'https://api.github.com'));
        $repositories = new WatchedRepositories([$this->project => ['github' => $this->repository]]);
        $reads = new PullRequestReads($wiring->calls, $wiring->tokens, new NextLinks());
        $moments = new GitHubMoments();

        return new GitHubOwnerApprovals(new GitHubIssueComments($wiring->calls, $wiring->tokens, $repositories, '12345'), new GitHubOwnerReviews($reads, $moments), new GitHubHeadPushes($reads, $moments), new GitHubCommentEdits($wiring->calls, $wiring->tokens), $repositories, new PushApproval(), new OwnerSendBack(), $moments, $owner);
    }

    // One watcher pass into the ledger, through read marks of its own, so every pass reads GitHub's answers again.
    public function recordIn(Ledger $ledger, Redactor $redactor, ?string $listedHead = null): void
    {
        $heads = new OwnerApprovedHeads(new WatchedHeads($ledger), $this->reader(), new ChangePublications(new LockFactory(new InMemoryStore())), new WatcherLedger($ledger), $redactor, new OwnerDecisionReads(new ArrayAdapter(), new MockClock('2026-11-25 12:05:00')));

        $listed = new OpenChange(new ChangeId('https://github.com/'.$this->repository.'/pull/'.$this->number), new CommitId($listedHead ?? $this->head), new DateTimeImmutable('2026-11-25T12:00:00+00:00'));
        $heads->recordFor($this->project, $listed);
        $heads->recordEarlierFor($this->project, $listed);
    }

    public function answer(string $path, string $query, string $body): ?MockResponse
    {
        parse_str($query, $parameters);
        $page = is_numeric($parameters['page'] ?? null) ? (int) $parameters['page'] : 1;
        $what = $this->asked($path);

        if (null === $what) {
            return null;
        }

        $this->read[] = $what;

        if (array_key_exists($what, $this->statuses)) {
            return new MockResponse('{"message":"refused"}', ['http_code' => $this->statuses[$what]]);
        }

        return match ($what) {
            'comments' => $this->page($this->comments, $page),
            'reviews' => $this->page($this->reviews, $page),
            'pushes' => $this->json($this->pushes),
            'edits' => $this->edits($body),
            default => $this->json(['number' => $this->number, 'state' => 'open', 'head' => $this->source]),
        };
    }

    // With the pull request's number, because GitHub's node ids are unique across pull requests and the edit read names nothing else.
    private function nodeWith(?string $lastEdit): string
    {
        $node = 'IC_'.$this->number.'_'.count($this->comments);
        $this->lastEdits[$node] = $lastEdit;

        return $node;
    }

    private function asked(string $path): ?string
    {
        $source = is_array($this->source['repo'] ?? null) ? ($this->source['repo']['full_name'] ?? null) : null;

        return match ($path) {
            '/graphql' => 'edits',
            '/repos/'.$this->repository.'/issues/'.$this->number.'/comments' => 'comments',
            '/repos/'.$this->repository.'/pulls/'.$this->number.'/reviews' => 'reviews',
            '/repos/'.$this->repository.'/pulls/'.$this->number => 'pull',
            '/repos/'.(is_string($source) ? $source : '').'/activity' => 'pushes',
            default => null,
        };
    }

    /**
     * @param list<mixed> $entries
     */
    private function page(array $entries, int $page): MockResponse
    {
        $more = count($entries) > $page * self::PAGE_SIZE;

        return new MockResponse(json_encode(array_slice($entries, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE), JSON_THROW_ON_ERROR), ['response_headers' => $more ? ['Link' => '<https://api.github.com/next>; rel="next"'] : []]);
    }

    /**
     * @param array<mixed> $answer
     */
    private function json(array $answer): MockResponse
    {
        return new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR));
    }

    private function edits(string $body): MockResponse
    {
        $request = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $variables = is_array($request) ? ($request['variables'] ?? null) : null;
        $asked = is_array($variables) && is_array($variables['ids'] ?? null) ? $variables['ids'] : [];
        $known = array_intersect_key($this->lastEdits, array_flip(array_filter($asked, is_string(...))));

        return $this->json(['data' => ['nodes' => array_map(static fn (string $id, ?string $at): array => ['id' => $id, 'lastEditedAt' => $at, 'includesCreatedEdit' => null !== $at], array_keys($known), $known)]]);
    }
}
