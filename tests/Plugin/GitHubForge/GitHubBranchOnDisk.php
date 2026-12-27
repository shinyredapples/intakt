<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use LogicException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\Process;

// GitHub's side of a branch deletion over a real bare remote, because only a remote that holds the branch can show which commit survives. Both of GitHub's deletions are played, the REST one that names no commit too, so a forge that goes back to it loses the pushed commit here as it would on GitHub.
final class GitHubBranchOnDisk
{
    public const string BRANCH = 'intakt/7-old';
    public const string REPOSITORY_ID = 'R_widgets';

    /** @var list<array{name: string, beforeOid: string, afterOid: string}> */
    public array $refUpdates = [];

    public readonly string $archived;
    public readonly string $pushed;

    private readonly string $root;
    private bool $pushesAfterTheRead = false;

    public function __construct()
    {
        $this->root = sys_get_temp_dir().'/intakt-github-branch-'.bin2hex(random_bytes(6));
        $this->git('init', '--quiet', '--bare', $this->remote());
        $this->git('init', '--quiet', '--bare', $this->clone());
        $this->archived = $this->commit('archived');
        $this->pushed = $this->commit('pushed', '-p', $this->archived);
        $this->push($this->archived);
    }

    public function remove(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function pushRightAfterTheFinalRead(): void
    {
        $this->pushesAfterTheRead = true;
    }

    public function head(): string
    {
        return $this->git('-C', $this->remote(), 'for-each-ref', '--format=%(objectname)', $this->ref());
    }

    public function answer(string $method, string $url, string $body): MockResponse
    {
        $repository = 'https://api.github.com/repos/acme/widgets';

        return match ($method.' '.$url) {
            'GET '.$repository => new MockResponse(sprintf('{"node_id":"%s","default_branch":"main"}', self::REPOSITORY_ID)),
            'GET '.$repository.'/branches/'.self::BRANCH => $this->finalRead(),
            'DELETE '.$repository.'/git/'.$this->ref() => $this->restDeletion(),
            'POST https://api.github.com/graphql' => $this->updateRefs(json_decode($body, true, flags: JSON_THROW_ON_ERROR)),
            default => throw new LogicException('No such call on this GitHub: '.$method.' '.$url),
        };
    }

    private function remote(): string
    {
        return $this->root.'/github.git';
    }

    private function git(string ...$arguments): string
    {
        return trim($this->process(...$arguments)->mustRun()->getOutput());
    }

    private function process(string ...$arguments): Process
    {
        return new Process(['git', ...$arguments], null, ['GIT_DIR' => false, 'GIT_WORK_TREE' => false]);
    }

    private function clone(): string
    {
        return $this->root.'/clone.git';
    }

    private function commit(string $message, string ...$parents): string
    {
        return $this->git('-C', $this->clone(), '-c', 'user.name=Alice', '-c', 'user.email=alice@example.com', 'commit-tree', $this->git('-C', $this->clone(), 'mktree'), '-m', $message, ...$parents);
    }

    private function push(string $commit): void
    {
        $this->git('-C', $this->clone(), 'push', '--quiet', $this->remote(), $commit.':'.$this->ref());
    }

    private function ref(): string
    {
        return 'refs/heads/'.self::BRANCH;
    }

    // The answer is made before the push, because the forge must have seen the archived head for the push to fall between its check and its delete.
    private function finalRead(): MockResponse
    {
        $answer = new MockResponse(sprintf('{"name":"%s","commit":{"sha":"%s"},"protected":false}', self::BRANCH, $this->head()));
        if ($this->pushesAfterTheRead) {
            $this->push($this->pushed);
        }

        return $answer;
    }

    private function restDeletion(): MockResponse
    {
        $this->git('-C', $this->remote(), 'update-ref', '-d', $this->ref());

        return new MockResponse('', ['http_code' => 204]);
    }

    // As GitHub's schema describes `updateRefs`: the ref must point at `beforeOid`, an `afterOid` of zeros deletes it, and the payload holds only the caller's `clientMutationId`. Played with git's own deletion, because it too compares and deletes under the ref's lock.
    private function updateRefs(mixed $request): MockResponse
    {
        $asked = [
            'name' => $this->textAt($request, 'variables', 'input', 'refUpdates', 0, 'name'),
            'beforeOid' => $this->textAt($request, 'variables', 'input', 'refUpdates', 0, 'beforeOid'),
            'afterOid' => $this->textAt($request, 'variables', 'input', 'refUpdates', 0, 'afterOid'),
        ];
        if (!str_contains($this->textAt($request, 'query'), 'updateRefs(input: $input)') || self::REPOSITORY_ID !== $this->textAt($request, 'variables', 'input', 'repositoryId') || str_repeat('0', 40) !== $asked['afterOid']) {
            throw new LogicException('Not a deletion through updateRefs in this repository.');
        }

        $this->refUpdates[] = $asked;
        // Without a `beforeOid` the deletion is unconditional, because GitHub's schema leaves that field optional.
        $deletion = $this->process('-C', $this->remote(), 'update-ref', '-d', $asked['name'], ...array_filter([$asked['beforeOid']], static fn (string $commit): bool => '' !== $commit));
        $deletion->run();

        return new MockResponse($deletion->isSuccessful()
            ? sprintf('{"data":{"updateRefs":{"clientMutationId":"%s"}}}', $this->textAt($request, 'variables', 'input', 'clientMutationId'))
            : '{"data":{"updateRefs":null},"errors":[{"type":"UNPROCESSABLE","path":["updateRefs"],"message":"The ref does not point at beforeOid."}]}');
    }

    private function textAt(mixed $data, int|string ...$keys): string
    {
        foreach ($keys as $key) {
            $data = is_array($data) ? ($data[$key] ?? null) : null;
        }

        return is_string($data) ? $data : '';
    }
}
