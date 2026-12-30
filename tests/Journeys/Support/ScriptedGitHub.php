<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use LogicException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\MockResponse;

// Answers the GitHub API of the one demo repository from the scripted forge, so Intakt's own GitHub code opens the pull request; a request it does not know throws, so a journey never passes on an answer nobody wrote.
final readonly class ScriptedGitHub
{
    public const string APP_ID = '12345';
    public const string INSTALLATION = '678';
    public const array PERMISSIONS = ['contents' => 'write', 'issues' => 'write', 'pull_requests' => 'write'];

    private const string API = 'https://api.github.com';
    private const string PULLS = '/repos/'.TaskForge::REPOSITORY.'/pulls';
    private const string APP_SLUG = 'intakt-demo';

    public function __construct(
        private TaskForge $forge,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        // As a host that is down, because the board reads the server's own figures through the same client and shows them as unavailable then.
        $path = str_starts_with($url, self::API.'/') ? parse_url($url, PHP_URL_PATH) : throw new TransportException('A journey reaches no host, but this was asked for: '.$method.' '.$url);

        return match ($method.' '.$path) {
            // Who the App is and what it may do, because Intakt reads both back before it writes anything.
            'GET /app' => $this->answer(['slug' => self::APP_SLUG]),
            'GET /app/installations/'.self::INSTALLATION => $this->answer(['permissions' => self::PERMISSIONS]),
            'POST /app/installations/'.self::INSTALLATION.'/access_tokens' => $this->answer(['token' => 'journey', 'expires_at' => $this->clock->now()->modify('+1 hour')->format(DATE_ATOM)], 201),
            'GET /installation/repositories' => $this->answer(['total_count' => 1, 'repositories' => [['full_name' => TaskForge::REPOSITORY]]]),
            'GET '.self::PULLS => $this->answer($this->listedPulls()),
            'POST '.self::PULLS => $this->openedPull($options['body'] ?? null),
            default => throw new LogicException('The scripted forge has no answer to '.$method.' '.$path),
        };
    }

    /**
     * @param array<mixed> $answer
     */
    private function answer(array $answer, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR), ['http_code' => $status]);
    }

    /**
     * @return list<array<mixed>>
     */
    private function listedPulls(): array
    {
        $pull = $this->forge->pullRequest();

        return null === $pull ? [] : [$pull];
    }

    private function openedPull(mixed $body): MockResponse
    {
        $asked = json_decode(is_string($body) ? $body : '', true, flags: JSON_THROW_ON_ERROR);
        $branch = is_array($asked) && is_string($asked['head'] ?? null) ? $asked['head'] : '';
        // Refused as GitHub refuses it, because a pull request of a branch nobody pushed would hide a failed push.
        $head = '' === $branch ? null : $this->forge->headOf($branch);
        if (!is_array($asked) || null === $head) {
            return $this->answer(['message' => 'Validation Failed'], 422);
        }

        $this->forge->openPullRequest([
            'number' => TaskForge::PULL_REQUEST,
            'state' => 'open',
            'title' => $asked['title'] ?? null,
            'body' => $asked['body'] ?? null,
            'base' => ['ref' => $asked['base'] ?? null],
            'head' => ['ref' => $branch, 'sha' => $head],
            'user' => ['login' => self::APP_SLUG.'[bot]'],
        ]);

        return $this->answer(['number' => TaskForge::PULL_REQUEST], 201);
    }
}
