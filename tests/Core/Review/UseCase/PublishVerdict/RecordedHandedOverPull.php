<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Tests\Plugin\GitHubForge\RecordedOwnerDecisions;
use Intakt\Tests\Plugin\GitHubForge\RecordedStatusOfPullRequest;
use Intakt\Tests\Plugin\GitHubForge\RecordedTrust;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// One open pull request in the shapes GitHub answers its listing, CI, merge state, comments, reviews, labels and statuses, and what Intakt wrote to it, so an install's own adapters carry a head from its review to the owner's answer.
final class RecordedHandedOverPull
{
    public const string ADDRESS = 'https://github.com/acme/widget/pull/4';

    private const string REPOSITORY = '/repos/acme/widget';

    // Null while the run still goes, because GitHub gives a run its conclusion only once it completed.
    public ?string $ciConclusion = 'success';

    public bool $mergeable = true;

    public bool $takesComments = true;

    // False for a comment GitHub stores while its answer never arrives, because a worker that stops there leaves a request no ledger line records.
    public bool $answersComments = true;

    // False while GitHub takes only the first comment of a longer request, because a worker that stops there leaves a list half posted.
    public bool $takesFurtherParts = true;

    public bool $takesStatuses = true;

    // Set by the test, because GitHub names the newest commit of main the head holds as the merge base of its comparison.
    public string $mainInHead = '';

    public string $author = RecordedTrust::OWN_IDENTITY;

    public DateTimeImmutable $updatedAt;

    public readonly RecordedStatusOfPullRequest $conversation;

    public readonly RecordedOwnerDecisions $owner;

    /** @var list<array{state: string, description: string}> */
    public array $statuses = [];

    public function __construct(
        private readonly RecordedTrust $trust,
        private string $head,
    ) {
        $this->updatedAt = new DateTimeImmutable('2026-11-25T08:30:00+00:00');
        $this->conversation = new RecordedStatusOfPullRequest(self::REPOSITORY.'/issues/4', RecordedTrust::OWN_IDENTITY);
        $this->owner = new RecordedOwnerDecisions('acme/widget', 4, $head);
    }

    /**
     * @param array<mixed> $options
     */
    public function answer(string $method, string $url, array $options): ResponseInterface
    {
        // Escaped here, because the HTTP client sends the brackets of `[bot]` as they are, which GitHub accepts and RFC 3986 does not.
        $address = new Uri(strtr($url, ['[' => '%5B', ']' => '%5D']));
        $path = $address->getPath();
        $body = is_string($options['body'] ?? null) ? $options['body'] : '';
        $this->conversation->othersComments = $this->owner->comments;

        return match (true) {
            self::REPOSITORY === $path => $this->json(['default_branch' => 'main']),
            self::REPOSITORY.'/pulls' === $path => $this->json([$this->pull()]),
            self::REPOSITORY.'/pulls/4' === $path => $this->json($this->pull()),
            self::REPOSITORY.'/compare/main...'.$this->head === $path => $this->json(['merge_base_commit' => ['sha' => $this->mainInHead]]),
            self::REPOSITORY.'/actions/runs' === $path => $this->json(['workflow_runs' => str_contains((string) $address->getQuery(), $this->head) ? [$this->run()] : []]),
            self::REPOSITORY.'/commits/'.$this->head.'/check-suites' === $path => $this->json(['check_suites' => []]),
            self::REPOSITORY.'/commits/'.$this->head.'/status' === $path => $this->json(['sha' => $this->head, 'statuses' => array_map(static fn (array $status): array => [...$status, 'context' => 'intakt/review'], array_slice($this->statuses, -1))]),
            'POST' === $method && self::REPOSITORY.'/issues/4/comments' === $path && $this->refuses($body) => $this->unavailable(),
            self::REPOSITORY.'/statuses/'.$this->head === $path => $this->stored($body),
            !$this->answersComments && 'POST' === $method && self::REPOSITORY.'/issues/4/comments' === $path => $this->storedWithoutAnAnswer($method, $path, $body),
            $this->conversation->answers($path) => $this->conversation->answer($method, $path, $body),
            default => $this->owner->answer($path, (string) $address->getQuery(), $body) ?? $this->trust->answer($url, $options),
        };
    }

    // Both move, because a push changes the pull request's head and the branch's record.
    public function pushed(string $head): void
    {
        $this->head = $head;
        $this->owner->source['sha'] = $head;
        $this->owner->pushes = [$this->owner->push($head, $this->updatedAt->format('Y-m-d\TH:i:s\Z')), ...$this->owner->pushes];
    }

    // The run as the watcher's recorded reads take it, so the watcher and the readiness check see one CI.
    /**
     * @return array<string, mixed>
     */
    public function run(): array
    {
        return ['name' => 'ci', 'workflow_id' => 10, 'run_number' => 1, 'run_attempt' => 1, 'event' => 'pull_request', 'head_sha' => $this->head, 'status' => null === $this->ciConclusion ? 'in_progress' : 'completed', 'conclusion' => $this->ciConclusion, 'created_at' => '2026-11-25T08:31:00Z', 'pull_requests' => [['number' => 4]]];
    }

    /**
     * @param array<mixed> $answer
     */
    private function json(array $answer): MockResponse
    {
        return new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function pull(): array
    {
        return [
            'number' => 4,
            'html_url' => self::ADDRESS,
            'state' => 'open',
            'merged' => false,
            'mergeable' => $this->mergeable,
            'updated_at' => $this->updatedAt->format('Y-m-d\TH:i:s\Z'),
            'user' => ['login' => $this->author, 'type' => 'Bot'],
            'head' => $this->owner->source,
            'base' => ['ref' => 'main', 'repo' => ['default_branch' => 'main']],
        ];
    }

    private function refuses(string $comment): bool
    {
        return !$this->takesComments || (!$this->takesFurtherParts && str_contains($comment, ', continued'));
    }

    private function unavailable(): MockResponse
    {
        return new MockResponse('{"message":"unavailable"}', ['http_code' => 503]);
    }

    private function stored(string $body): MockResponse
    {
        if (!$this->takesStatuses) {
            return $this->unavailable();
        }

        $status = (array) json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $this->statuses[] = ['state' => is_string($status['state'] ?? null) ? $status['state'] : '', 'description' => is_string($status['description'] ?? null) ? $status['description'] : ''];

        return new MockResponse('{}', ['http_code' => 201]);
    }

    private function storedWithoutAnAnswer(string $method, string $path, string $body): MockResponse
    {
        $this->conversation->answer($method, $path, $body);

        return $this->unavailable();
    }
}
