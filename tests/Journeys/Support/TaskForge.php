<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// The scripted forge on disk: the bare remote, the open issue and the pull request, because every step of a journey is a console process of its own and they must all see one forge.
final readonly class TaskForge
{
    // The repository tests/Core/Build/LocalRemote.php lets a test swap for a local one.
    public const string REPOSITORY = 'acme/alpha';
    public const string MAIN = 'main';
    public const int ISSUE = 1;
    public const int PULL_REQUEST = 2;

    private const int GIT_SECONDS = 30;

    public function __construct(
        public string $directory,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    public function remote(): string
    {
        return $this->directory.'/remote.git';
    }

    // In the format tests/Core/Build/RecordedIssues.php reads, which stands for GitHub's listing of the open issues.
    public function issueRecording(): string
    {
        return $this->directory.'/open-issues.json';
    }

    public function pullRequestAddress(): string
    {
        return sprintf('https://github.com/%s/pull/%d', self::REPOSITORY, self::PULL_REQUEST);
    }

    public function fileIssue(string $title, string $body, string $label): void
    {
        $this->keep($this->issueRecording(), [[
            'number' => self::ISSUE,
            'title' => $title,
            'body' => $body,
            'labels' => [['name' => $label]],
            'user' => ['login' => 'maintainer'],
            'updated_at' => '2026-11-20T09:00:00+00:00',
        ]]);
    }

    /**
     * @param array<string, mixed> $pull
     */
    public function openPullRequest(array $pull): void
    {
        $this->keep($this->pullRequestFile(), $pull);
    }

    // Null while nobody opened one.
    /**
     * @return array<mixed>|null
     */
    public function pullRequest(): ?array
    {
        if (!$this->filesystem->exists($this->pullRequestFile())) {
            return null;
        }

        $kept = json_decode($this->filesystem->readFile($this->pullRequestFile()), true, flags: JSON_THROW_ON_ERROR);

        return is_array($kept) ? $kept : null;
    }

    public function headOf(string $branch): ?string
    {
        $head = $this->git('for-each-ref', '--format=%(objectname)', 'refs/heads/'.$branch);

        return '' === $head ? null : $head;
    }

    public function fileOn(string $branch, string $path): string
    {
        return $this->git('show', $branch.':'.$path);
    }

    private function pullRequestFile(): string
    {
        return $this->directory.'/pull-request.json';
    }

    private function git(string ...$arguments): string
    {
        return trim(new Process(['git', ...array_values($arguments)], $this->remote(), timeout: self::GIT_SECONDS)->mustRun()->getOutput());
    }

    /**
     * @param array<mixed> $value
     */
    private function keep(string $file, array $value): void
    {
        $this->filesystem->dumpFile($file, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
