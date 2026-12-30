<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use LogicException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Response\MockResponse;

// GitHub's API for a journey's task and its pull request, so Intakt's own GitHub code runs up to the request. Git facts come from the bare remote and the rest from the writes kept in the journey's folder, because each worker of the journey is a process of its own and must see what an earlier one did. A request nothing is recorded for fails, because an invented answer could approve or land a change.
/**
 * @phpstan-type Write array{method: string, path: string, body: array<mixed>, at: string}
 */
final readonly class ScriptedGitHub
{
    public const string APP_ID = '12345';
    public const string INSTALLATION_ID = '678';
    public const array PERMISSIONS = ['contents' => 'write', 'issues' => 'write', 'pull_requests' => 'write'];
    public const string REPOSITORY = 'acme/alpha';
    public const string LOGIN = self::SLUG.'[bot]';
    public const string TASK = self::ROOT.'/issues/'.TaskInstall::ISSUE;
    public const string THREAD = self::ROOT.'/issues/'.TaskRemote::PULL_REQUEST;
    public const string STATUSES = self::ROOT.'/statuses/';
    private const string SLUG = 'intakt-journey';
    private const string ROOT = '/repos/'.self::REPOSITORY;
    private const string PULL_REQUEST = self::ROOT.'/pulls/'.TaskRemote::PULL_REQUEST;
    private const string INSTALLATION = '/app/installations/'.self::INSTALLATION_ID;
    private const string API = 'https://api.github.com';
    private const string MOMENT = 'Y-m-d\TH:i:s\Z';
    private const string WRITES = 'github-writes.jsonl';
    private const string REPOSITORY_ID = 'R_alpha';
    private const string TASK_BRANCH = 'refs/heads/'.TaskInstall::BRANCH;
    private const string DELETION = <<<'GRAPHQL'
        mutation ($input: UpdateRefsInput!) {
          updateRefs(input: $input) { clientMutationId }
        }
        GRAPHQL;

    public function __construct(
        private string $folder,
        private ClockInterface $clock,
    ) {
    }

    // The address and the options as MockHttpClient hands them over, so this object is the client's response factory.
    /**
     * @param array<mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        $path = str_starts_with($url, self::API.'/') ? rawurldecode((string) parse_url($url, PHP_URL_PATH)) : throw $this->unrecorded($method, $url);
        $body = is_string($options['body'] ?? null) && '' !== $options['body'] ? (array) json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR) : [];

        return match ($method.' '.$path) {
            'POST '.self::INSTALLATION.'/access_tokens' => $this->json(['token' => bin2hex(random_bytes(8)), 'expires_at' => $this->clock->now()->modify('+1 hour')->format(self::MOMENT)], 201),
            'POST /graphql' => $this->json($this->deletedBranch($body)),
            default => 'GET' === $method ? $this->json($this->read($path)) : $this->written($method, $path, $body),
        };
    }

    /**
     * @return list<Write>
     */
    public static function writesIn(string $folder): array
    {
        $file = $folder.'/'.self::WRITES;
        /** @var list<Write> $writes */
        $writes = is_file($file)
            ? array_map(static fn (string $line): mixed => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim((string) file_get_contents($file))))
            : [];

        return $writes;
    }

    private function unrecorded(string $method, string $address): LogicException
    {
        return new LogicException(sprintf('The scripted GitHub has no recorded answer to %s %s.', $method, $address));
    }

    /**
     * @param array<mixed> $answer
     */
    private function json(array $answer, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
    }

    // Compared as a whole with the one deletion recorded, because every mutation goes to this address and another one answered as a deletion would hide what Intakt really asked for.
    /**
     * @param array<mixed> $sent
     *
     * @return array<mixed>
     */
    private function deletedBranch(array $sent): array
    {
        $head = array_first($this->remote()->lines('for-each-ref', '--format=%(objectname)', self::TASK_BRANCH));
        if (null === $head || $this->deletionAt($head) !== $sent) {
            throw $this->unrecorded('POST', '/graphql');
        }

        $this->remote()->lines('update-ref', '-d', self::TASK_BRANCH, $head);

        return ['data' => ['updateRefs' => ['clientMutationId' => $head]]];
    }

    // At the commit the branch is at, because GitHub too refuses to delete a branch that moved off the named one.
    /**
     * @return array<string, mixed>
     */
    private function deletionAt(string $head): array
    {
        return [
            'query' => self::DELETION,
            'variables' => ['input' => [
                'clientMutationId' => $head,
                'repositoryId' => self::REPOSITORY_ID,
                'refUpdates' => [['name' => self::TASK_BRANCH, 'beforeOid' => $head, 'afterOid' => str_repeat('0', 40)]],
            ]],
        ];
    }

    /**
     * @return array<mixed>
     */
    private function read(string $path): array
    {
        return match ($path) {
            '/app' => ['id' => (int) self::APP_ID, 'slug' => self::SLUG],
            self::INSTALLATION => ['id' => (int) self::INSTALLATION_ID, 'permissions' => self::PERMISSIONS],
            '/installation/repositories' => ['total_count' => 1, 'repositories' => [['full_name' => self::REPOSITORY]]],
            self::ROOT => ['full_name' => self::REPOSITORY, 'node_id' => self::REPOSITORY_ID, 'default_branch' => 'main'],
            self::ROOT.'/branches' => array_map($this->branch(...), $this->remote()->lines('for-each-ref', '--format=%(refname:short)', 'refs/heads')),
            self::ROOT.'/branches/main', self::ROOT.'/branches/'.TaskInstall::BRANCH => $this->branch(substr($path, strlen(self::ROOT.'/branches/'))),
            // None, because the pull request's own CI comes from the watcher's recording and main has had no run yet.
            self::ROOT.'/actions/runs', self::ROOT.'/actions/workflows/ci.yml/runs' => ['total_count' => 0, 'workflow_runs' => []],
            self::ROOT.'/pulls' => [$this->pullRequest()],
            self::PULL_REQUEST => $this->pullRequest(),
            self::TASK => $this->task(),
            self::TASK.'/comments' => $this->comments(self::TASK),
            self::THREAD.'/comments' => $this->comments(self::THREAD),
            self::THREAD.'/labels' => $this->labels(),
            self::THREAD.'/events' => [],
            default => $this->comparison($path) ?? throw $this->unrecorded('GET', $path),
        };
    }

    /**
     * @return array<mixed>
     */
    private function branch(string $name): array
    {
        return ['name' => $name, 'commit' => ['sha' => $this->remote()->lines('rev-parse', 'refs/heads/'.$name)[0]], 'protected' => false];
    }

    /**
     * @return array<mixed>
     */
    private function pullRequest(): array
    {
        $opened = array_last(ScriptedForge::requestsIn($this->folder)) ?? throw $this->unrecorded('GET', self::PULL_REQUEST);
        $merged = $this->remote()->holdsPullRequestOnMain();

        return [
            'number' => TaskRemote::PULL_REQUEST,
            'html_url' => ScriptedForge::PULL_REQUEST,
            'state' => $merged ? 'closed' : 'open',
            'merged' => $merged,
            'merged_at' => $merged ? $this->clock->now()->format(self::MOMENT) : null,
            'mergeable' => true,
            'draft' => false,
            'locked' => false,
            'title' => $opened['title'],
            'body' => $opened['body'],
            'user' => ['login' => self::LOGIN],
            'head' => ['ref' => $opened['head'], 'sha' => $this->remote()->pullRequestHead(), 'repo' => ['full_name' => self::REPOSITORY]],
            'base' => ['ref' => $opened['base'], 'repo' => ['full_name' => self::REPOSITORY, 'default_branch' => 'main']],
            'labels' => $this->labels(),
            'assignees' => [],
            'milestone' => null,
            'comments' => count($this->comments(self::THREAD)),
            'review_comments' => 0,
            'updated_at' => $this->updatedAt(self::THREAD),
        ];
    }

    /**
     * @return array<mixed>
     */
    private function task(): array
    {
        $closed = array_any($this->writesTo(self::TASK), static fn (array $write): bool => 'closed' === ($write['body']['state'] ?? null));

        return [
            'number' => TaskInstall::ISSUE,
            'state' => $closed ? 'closed' : 'open',
            'labels' => [['name' => 'intakt']],
            'updated_at' => $this->updatedAt(self::TASK),
        ];
    }

    /**
     * @return list<array<mixed>>
     */
    private function comments(string $item): array
    {
        return array_map(static fn (array $write): array => [
            'body' => $write['body']['body'] ?? '',
            'user' => ['login' => self::LOGIN, 'type' => 'Bot'],
            'created_at' => $write['at'],
            'updated_at' => $write['at'],
            'performed_via_github_app' => ['id' => (int) self::APP_ID],
        ], $this->writesTo($item.'/comments'));
    }

    // Only added ones, because no step of the journey takes a label off, and an unrecorded removal fails.
    /**
     * @return list<array{name: mixed}>
     */
    private function labels(): array
    {
        $added = array_merge([], ...array_map(static fn (array $write): array => array_values((array) ($write['body']['labels'] ?? [])), $this->writesTo(self::THREAD.'/labels')));

        return array_map(static fn (mixed $label): array => ['name' => $label], $added);
    }

    // As GitHub moves it with every write to the item, whichever came last, because a landing refuses an item that changed after the hand-over.
    private function updatedAt(string $item): string
    {
        return array_last($this->writesTo($item, $item.'/labels', $item.'/comments'))['at'] ?? TaskInstall::RECORDED_AT;
    }

    /**
     * @return list<Write>
     */
    private function writesTo(string ...$paths): array
    {
        return array_values(array_filter(self::writesIn($this->folder), static fn (array $write): bool => in_array($write['path'], $paths, true)));
    }

    // Asked of the remote for any two commits it holds, because Intakt compares main's commit as well as main with the head.
    /**
     * @return ?array<mixed>
     */
    private function comparison(string $path): ?array
    {
        if (1 !== preg_match('#^'.self::ROOT.'/compare/(?<base>main|[0-9a-f]{40})\.\.\.(?<head>[0-9a-f]{40})$#D', $path, $compared)) {
            return null;
        }

        $remote = $this->remote();
        [$base] = $remote->lines('rev-parse', $compared['base']);
        [$mergeBase] = $remote->lines('merge-base', $base, $compared['head']);
        // From the commits and not from the files, because an empty commit is ahead too and a diverged head changes files as well.
        $status = match (true) {
            $base === $compared['head'] => 'identical',
            $base === $mergeBase => 'ahead',
            $compared['head'] === $mergeBase => 'behind',
            default => 'diverged',
        };
        $files = array_map(static fn (string $line): array => ['filename' => substr($line, 2), 'status' => ['A' => 'added', 'M' => 'modified', 'D' => 'removed'][$line[0]]], $remote->lines('diff', '--name-status', '--no-renames', $mergeBase, $compared['head']));

        return ['status' => $status,'merge_base_commit' => ['sha' => $mergeBase], 'files' => $files];
    }

    /**
     * @param array<mixed> $body
     */
    private function written(string $method, string $path, array $body): MockResponse
    {
        $recorded = 'PATCH' === $method ? [self::TASK] : [self::TASK.'/comments', self::THREAD.'/comments', self::THREAD.'/labels', self::STATUSES.$this->remote()->pullRequestHead()];
        if (!in_array($method, ['PATCH', 'POST'], true) || !in_array($path, $recorded, true)) {
            throw $this->unrecorded($method, $path);
        }

        new Filesystem()->appendToFile($this->folder.'/'.self::WRITES, json_encode(['method' => $method, 'path' => $path, 'body' => $body, 'at' => $this->clock->now()->format(self::MOMENT)], JSON_THROW_ON_ERROR)."\n", true);

        return match ($path) {
            self::TASK => $this->json($this->task()),
            self::TASK.'/comments', self::THREAD.'/comments' => $this->json(array_last($this->comments(substr($path, 0, -strlen('/comments')))) ?? [], 201),
            default => $this->json($body, 201),
        };
    }

    private function remote(): TaskRemote
    {
        return new TaskRemote(TaskInstall::remoteIn($this->folder));
    }
}
