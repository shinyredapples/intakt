<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\PushBranch;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\BranchGit;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\MergeMainIntoBranch;
use Intakt\Core\Git\UseCase\PushBranch\SignedCommits;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Tests\Core\Git\TemporaryRepository;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// The forge's repository as a bare remote, the project's mirror cloned from it and a work tree that writes the commits, because a merge at landing is only proven on what git really fetched, merged and pushed.
final readonly class MergeScenario
{
    public const string PROJECT = 'alpha';

    public TemporaryRepository $work;
    public string $remote;
    public string $key;
    public LockFactory $locks;
    public MockClock $clock;
    private string $folder;
    private string $path;
    private string $realGit;

    public function __construct()
    {
        $this->path = (string) getenv('PATH');
        $this->realGit = new ExecutableFinder()->find('git') ?? throw new RuntimeException('git is not on PATH.');
        $this->folder = sys_get_temp_dir().'/intakt-merge-'.bin2hex(random_bytes(6));
        mkdir($this->folder.'/mirrors', recursive: true);
        $this->remote = $this->folder.'/remote.git';
        $this->key = PushScenario::generateKey($this->folder.'/orchestrator');
        $this->locks = new LockFactory(new InMemoryStore());
        $this->clock = new MockClock('2026-12-20 12:00:00', 'UTC');

        $this->work = new TemporaryRepository();
        $this->work->commitFile('a.txt', "one\n");
        $this->run(['init', '--quiet', '--bare', '--initial-branch=main', $this->remote], $this->folder);
        $this->run(['config', 'core.logAllRefUpdates', 'always'], $this->remote);
        $this->publish('main');
        $this->run(['clone', '--quiet', '--mirror', '--', $this->remote, $this->folder.'/mirrors/'.self::PROJECT.'.git'], $this->folder);
    }

    public function merges(): MergeMainIntoBranch
    {
        $git = new BranchGit(new HardenedGit(), new GuardedRun());

        return new MergeMainIntoBranch($git, new SignedCommits($git, new SigningKey($this->key, new Filesystem(), new GuardedRun())), $this->locks, new Mirrors($this->folder.'/mirrors'), $this->clock);
    }

    // Pushed at once, because the merge reads the branch from the remote and never from the work tree.
    public function branch(string $name, string $path, string $content): string
    {
        $this->work->checkout('main');
        $this->work->checkoutNewBranch($name);
        $head = $this->work->commitFile($path, $content);
        $this->publish($name);
        $this->work->checkout('main');

        return $head;
    }

    // Pushed as a fast-forward, because that is how a person or another landing moves a branch or main.
    public function commitOn(string $branch, string $path, string $content): string
    {
        $this->work->checkout($branch);
        $commit = $this->work->commitFile($path, $content);
        $this->publish($branch);
        $this->work->checkout('main');

        return $commit;
    }

    // An unsigned merge of main pushed to the branch, as a person would make it, so a test has a commit with the same parents as Intakt's prepared merge but another hash.
    public function mergeMainOn(string $branch): string
    {
        $this->work->checkout($branch);
        $merged = $this->work->merge('main');
        $this->publish($branch);
        $this->work->checkout('main');

        return $merged;
    }

    // Moved on the remote alone, because main moved forward onto a task branch's own commit is the case a fast-forward check would miss.
    public function move(string $branch, string $commit): void
    {
        $this->run(['update-ref', 'refs/heads/'.$branch, $commit], $this->remote);
    }

    // Through a git found first on PATH, because only a step inside the merge's own fetch shows a tip that moves between the merge's look at it and its fetch.
    public function moveDuringTheFetch(string $branch, string $commit): void
    {
        $this->interceptGit(sprintf(
            "if [ \"\$step\" = fetch ]; then %s --git-dir=%s update-ref refs/heads/%s %s || exit 1; fi\nexec %s \"\$@\"\n",
            escapeshellarg($this->realGit),
            escapeshellarg($this->remote),
            escapeshellarg($branch),
            escapeshellarg($commit),
            escapeshellarg($this->realGit),
        ));
    }

    // Every ls-remote after a git push that succeeded fails, because only that order shows how the merge treats a push it cannot read back.
    public function failReadsAfterThePush(): void
    {
        $marker = escapeshellarg($this->folder.'/pushed');
        $this->interceptGit(sprintf(
            "if [ \"\$step\" = ls-remote ] && [ -e %s ]; then exit 128; fi\nif [ \"\$step\" = push ]; then %s \"\$@\" || exit \$?; touch %s; exit 0; fi\nexec %s \"\$@\"\n",
            $marker,
            escapeshellarg($this->realGit),
            $marker,
            escapeshellarg($this->realGit),
        ));
    }

    public function request(string $branch, string $head, ?string $main = null): BranchMerge
    {
        return new BranchMerge(self::PROJECT, $branch, $head, 'main', $main ?? $this->tipOf('main'));
    }

    public function tipOf(string $branch): string
    {
        return trim($this->run(['rev-parse', '--verify', 'refs/heads/'.$branch], $this->remote));
    }

    // From the remote's own log, because its tip alone cannot tell one push of a commit from two.
    public function updatesOf(string $branch): int
    {
        return count(explode("\n", trim($this->run(['reflog', 'show', '--format=%H', 'refs/heads/'.$branch], $this->remote))));
    }

    /**
     * @return list<string>
     */
    public function parentsOf(string $commit): array
    {
        return array_slice(explode(' ', trim($this->run(['rev-list', '--parents', '-n', '1', $commit], $this->remote))), 1);
    }

    public function fileAt(string $commit, string $path): string
    {
        return $this->run(['show', $commit.':'.$path], $this->remote);
    }

    public function signatureOf(string $commit): string
    {
        return $this->run(['cat-file', 'commit', $commit], $this->remote);
    }

    public function remove(): void
    {
        $this->usePath($this->path);
        new Filesystem()->remove([$this->folder, $this->work->path]);
    }

    // The first of git's own steps among the arguments, because the options before it (-c name=value) never equal one.
    private function interceptGit(string $body): void
    {
        $script = "#!/bin/sh\nstep=\nfor argument; do case \"\$argument\" in fetch|push|ls-remote) step=\$argument; break;; esac; done\n".$body;
        mkdir($this->folder.'/bin');
        file_put_contents($this->folder.'/bin/git', $script);
        chmod($this->folder.'/bin/git', 0o755);
        $this->usePath($this->folder.'/bin:'.$this->path);
    }

    // In $_ENV too, because Symfony Process takes a variable from there before the process environment.
    private function usePath(string $path): void
    {
        putenv('PATH='.$path);
        if (array_key_exists('PATH', $_ENV)) {
            $_ENV['PATH'] = $path;
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function run(array $arguments, string $directory): string
    {
        $process = new Process(['git', ...$arguments], $directory);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new RuntimeException('git '.implode(' ', $arguments).' failed: '.$process->getErrorOutput());
        }

        return $process->getOutput();
    }

    private function publish(string $branch): void
    {
        $this->run(['push', '--quiet', '--force', $this->remote, $branch], $this->work->path);
    }
}
