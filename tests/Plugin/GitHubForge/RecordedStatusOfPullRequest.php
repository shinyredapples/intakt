<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Symfony\Component\HttpClient\Response\MockResponse;

// The labels, label events and comments of one pull request as GitHub answers them, so a watcher tick runs the real status adapter and a test reads what it left; a read can be made to fail as GitHub's does.
final class RecordedStatusOfPullRequest
{
    private const string MOMENT = '2026-11-25T10:00:00Z';

    /** @var list<string> */
    public array $labels = [];

    /** @var list<string> */
    public array $comments = [];

    public int $eventReadsToFail = 0;

    public int $commentReads = 0;

    public int $commentReadsToFail = 0;

    /** @var list<array<mixed>> */
    private array $events = [];

    /** @var list<array<mixed>> */
    private array $written = [];

    public function __construct(
        private readonly string $issuePath,
        private readonly string $own,
    ) {
    }

    public function applied(string $label, string $actor): void
    {
        $this->labels[] = $label;
        $this->events[] = ['event' => 'labeled', 'label' => ['name' => $label], 'actor' => ['login' => $actor], 'created_at' => self::MOMENT];
    }

    // Unedited and without an App, because only such a comment can count as the owner's approval (PushApproval).
    public function commented(string $author, string $body): void
    {
        $this->written[] = ['user' => ['login' => $author, 'type' => 'User'], 'body' => $body, 'created_at' => self::MOMENT, 'updated_at' => self::MOMENT, 'performed_via_github_app' => null];
    }

    // Through this App, as Intakt posts its verdict comment, because only an approval after the App's own verdict comment counts (GitHubOwnerApprovals); kept apart from the comments the test made the adapter post.
    public function postedByTheApp(string $body): void
    {
        $this->written[] = $this->byTheApp(['body' => $body]);
    }

    public function answers(string $path): bool
    {
        return str_starts_with($path, $this->issuePath.'/');
    }

    public function answer(string $method, string $path, string $body): MockResponse
    {
        $what = substr($path, strlen($this->issuePath.'/'));

        return match (true) {
            'GET' === $method && 'labels' === $what => $this->listing(array_map(static fn (string $label): array => ['name' => $label], $this->labels)),
            'GET' === $method && 'events' === $what => $this->eventsRead(),
            'GET' === $method && 'comments' === $what => $this->commentsRead(),
            'DELETE' === $method => $this->removal(rawurldecode(basename($path))),
            'comments' === $what => $this->comment($body),
            default => $this->addition($body),
        };
    }

    /**
     * @param list<array<mixed>> $entries
     */
    private function listing(array $entries): MockResponse
    {
        return new MockResponse(json_encode($entries, JSON_THROW_ON_ERROR));
    }

    private function eventsRead(): MockResponse
    {
        if ($this->eventReadsToFail > 0) {
            --$this->eventReadsToFail;

            return new MockResponse('{"message":"unavailable"}', ['http_code' => 503]);
        }

        return $this->listing($this->events);
    }

    private function commentsRead(): MockResponse
    {
        ++$this->commentReads;
        if ($this->commentReadsToFail > 0) {
            --$this->commentReadsToFail;

            return new MockResponse('{"message":"unavailable"}', ['http_code' => 503]);
        }

        return $this->listing($this->written);
    }

    private function removal(string $label): MockResponse
    {
        if (!in_array($label, $this->labels, true)) {
            return new MockResponse('{"message":"Label does not exist"}', ['http_code' => 404]);
        }

        $this->labels = array_values(array_diff($this->labels, [$label]));
        $this->events[] = ['event' => 'unlabeled', 'label' => ['name' => $label], 'actor' => ['login' => $this->own], 'created_at' => self::MOMENT];

        return new MockResponse('[]');
    }

    private function comment(string $body): MockResponse
    {
        $payload = (array) json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $this->comments[] = is_string($payload['body'] ?? null) ? $payload['body'] : '';
        $stored = $this->byTheApp($payload);
        $this->written[] = $stored;

        return new MockResponse(json_encode($stored, JSON_THROW_ON_ERROR), ['http_code' => 201]);
    }

    /**
     * @param array<mixed> $payload
     *
     * @return array<mixed>
     */
    private function byTheApp(array $payload): array
    {
        return [...$payload, 'user' => ['login' => $this->own, 'type' => 'Bot'], 'created_at' => self::MOMENT, 'updated_at' => self::MOMENT, 'performed_via_github_app' => ['id' => 12345]];
    }

    private function addition(string $body): MockResponse
    {
        foreach ((array) ((array) json_decode($body, true, flags: JSON_THROW_ON_ERROR))['labels'] as $label) {
            $this->applied(is_string($label) ? $label : '', $this->own);
        }

        return new MockResponse('[]');
    }
}
