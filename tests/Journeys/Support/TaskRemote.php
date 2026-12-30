<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// The sample project's content in a bare repository, standing for its GitHub repository, with what a build job hands back for one change to it, because a journey must reach neither GitHub nor a model.
final readonly class TaskRemote
{
    public const string FILE = 'src/shipping.js';
    public const string TITLE = 'feat(shop): charge shipping by weight';
    public const int PULL_REQUEST = 8;
    private const string PULL_REQUEST_HEAD = 'refs/pull/'.self::PULL_REQUEST.'/head';
    private const string SAMPLE = __DIR__.'/../../../fixtures/sample-repository';
    // Because a machine's own git settings (commit signing, hooks) must not reach the repositories a journey makes.
    private const array GIT_ENVIRONMENT = ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1'];
    private const array IDENTITY = ['-c', 'user.name=Builder', '-c', 'user.email=builder@example.com'];

    public function __construct(public string $path)
    {
    }

    public function create(): void
    {
        $files = new Filesystem();
        $seed = $this->path.'.seed';
        $files->mirror(self::SAMPLE.'/base', $seed);
        $this->git($seed, 'init', '--quiet', '--initial-branch=main');
        $this->commit($seed, 'Add the shop helpers');
        $this->git($seed, 'clone', '--quiet', '--bare', $seed, $this->path);
        $files->remove($seed);
    }

    // One output folder, because the scripted runner serves the same files to the build job and the check job.
    public function handBack(string $branch, string $output): void
    {
        $files = new Filesystem();
        $job = $this->path.'.job';
        $this->git(dirname($this->path), 'clone', '--quiet', $this->path, $job);
        $this->git($job, 'checkout', '--quiet', '-b', $branch);
        $files->copy(self::SAMPLE.'/pull-request/'.self::FILE, $job.'/'.self::FILE);
        $this->commit($job, self::TITLE);
        $files->mkdir($output);
        $this->git($job, 'bundle', 'create', '--quiet', $output.'/'.RunBuildJob::BUNDLE, $branch, '^origin/main');
        $files->dumpFile($output.'/'.RunBuildJob::PULL_REQUEST_TEXT, self::TITLE."\n\nCharges shipping by the weight of the parcel.\n");
        $files->dumpFile($output.'/'.RunCheckJob::RESULT, "passed\n");
        $files->dumpFile($output.'/'.RunCheckJob::LOG, "ok\n");
        $files->remove($job);
    }

    // The clone an owner names in the watch section, with the remote as its origin, because the review reads the change from it.
    public function cloneTo(string $directory): void
    {
        $this->git(dirname($this->path), 'clone', '--quiet', $this->path, $directory);
    }

    // The ref GitHub adds for an opened pull request, because Intakt fetches a reviewed head from it and not from the branch.
    public function showPullRequest(string $branch): string
    {
        $this->git($this->path, 'update-ref', self::PULL_REQUEST_HEAD, 'refs/heads/'.$branch);

        return $this->pullRequestHead();
    }

    public function pullRequestHead(): string
    {
        return $this->lines('rev-parse', '--verify', self::PULL_REQUEST_HEAD)[0];
    }

    // Asked of main alone, because GitHub calls a pull request merged once its base holds its head, whoever pushed it there.
    public function holdsPullRequestOnMain(): bool
    {
        return [] !== $this->lines('for-each-ref', '--contains='.$this->pullRequestHead(), 'refs/heads/main');
    }

    /**
     * @return list<string>
     */
    public function lines(string ...$question): array
    {
        $answer = trim($this->git($this->path, ...$question));

        return '' === $answer ? [] : explode("\n", $answer);
    }

    private function git(string $directory, string ...$arguments): string
    {
        return new Process(['git', ...array_values($arguments)], $directory, $this->environment())->mustRun()->getOutput();
    }

    /**
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        // Because an inherited GIT_DIR, GIT_WORK_TREE or GIT_INDEX_FILE (as inside a git hook) would make these commands write to the caller's repository.
        $inherited = array_filter(array_map(strval(...), array_keys([...getenv(), ...$_ENV])), static fn (string $name): bool => str_starts_with($name, 'GIT_'));

        return [...array_fill_keys($inherited, false), ...self::GIT_ENVIRONMENT];
    }

    private function commit(string $directory, string $message): void
    {
        $this->git($directory, 'add', '--all');
        $this->git($directory, ...self::IDENTITY, ...['commit', '--quiet', '-m', $message]);
    }
}
