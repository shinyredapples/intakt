<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\PushBranch;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\AdvanceMain;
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

        return new MergeMainIntoBranch($git, $this->signedCommits($git), $this->locks, $this->mirrors(), $this->clock);
    }

    public function advances(): AdvanceMain
    {
        $git = new BranchGit(new HardenedGit(), new GuardedRun());

        return new AdvanceMain($git, $this->signedCommits($git), $this->mirrors());
    }

    public function mirrors(): Mirrors
    {
        return new Mirrors($this->folder.'/mirrors');
    }

    // Pushed at once, because the merge reads the branch from the remote and never from the work tree; signed like every commit a build of Intakt pushes, because only such a head may land.
    public function branch(string $name, string $path, string $content): string
    {
        $this->work->checkout('main');
        $this->work->checkoutNewBranch($name);

        return $this->publishedSigned($name, $path, $content);
    }

    // Pushed as a fast-forward, because that is how a person or another landing moves a branch or main.
    public function commitOn(string $branch, string $path, string $content): string
    {
        $this->work->checkout($branch);

        return $this->publishedSigned($branch, $path, $content);
    }

    // Apart from commitOn(), because a held change is a commit made before its push.
    public function push(string $branch, string $commit): void
    {
        $this->run(['push', '--quiet', $this->remote, $commit.':refs/heads/'.$branch], $this->work->path);
    }

    public function unsignedCommitOn(string $branch, string $path, string $content): string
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

    // The work tree takes over what a landing moved main to, so the next commit on main builds on it as a person's would.
    public function followMainOnTheRemote(): void
    {
        $this->work->checkout('main');
        $this->run(['pull', '--quiet', '--ff-only', $this->remote, 'main'], $this->work->path);
    }

    // Moved on the remote alone, because main moved forward onto a task branch's own commit is the case a fast-forward check would miss.
    public function move(string $branch, string $commit): void
    {
        $this->run(['update-ref', 'refs/heads/'.$branch, $commit], $this->remote);
    }

    // Through a git found first on PATH, because only a step inside the merge's own fetch shows a tip that moves between the merge's look at it and its fetch.
    public function moveDuringTheFetch(string $branch, string $commit): void
    {
        $this->moveRightBefore('fetch', $branch, $commit);
    }

    // Between the landing's last look at main and its push, because only that order shows the push itself refusing.
    public function moveDuringThePush(string $branch, string $commit): void
    {
        $this->moveRightBefore('push', $branch, $commit);
    }

    // Main read once and fetched, then moved, because only that order shows a commit the mirror lacks to a second read.
    public function moveAfterTheFetch(string $branch, string $commit): void
    {
        $this->interceptGit(sprintf(
            "if [ \"\$step\" = fetch ]; then %s \"\$@\" || exit \$?; %s; exit; fi\nexec %s \"\$@\"\n",
            escapeshellarg($this->realGit),
            $this->moveCommand($branch, $commit),
            escapeshellarg($this->realGit),
        ));
    }

    // The first move makes the lease stale and the second follows the read-back's fetch, because the landing's own fetch comes before the push and must stay untouched.
    public function moveDuringThePushAndAfterTheNextFetch(string $branch, string $first, string $second): void
    {
        $marker = escapeshellarg($this->folder.'/pushed');
        $this->interceptGit(sprintf(
            "if [ \"\$step\" = push ]; then %s; touch %s; fi\nif [ \"\$step\" = fetch ] && [ -e %s ]; then %s \"\$@\" || exit \$?; %s; exit; fi\nexec %s \"\$@\"\n",
            $this->moveCommand($branch, $first),
            $marker,
            $marker,
            escapeshellarg($this->realGit),
            $this->moveCommand($branch, $second),
            escapeshellarg($this->realGit),
        ));
    }

    // Every ls-remote after a git push fails, also after a rejected one, because only that order shows how a push is treated that cannot be read back.
    public function failReadsAfterThePush(): void
    {
        $this->failReadsAfterThePushThatFollows(':');
    }

    // Moved first, because only a main that is already there makes git answer up to date to a push nobody can read back.
    public function moveDuringThePushAndFailTheReadsAfterIt(string $branch, string $commit): void
    {
        $this->failReadsAfterThePushThatFollows($this->moveCommand($branch, $commit));
    }

    public function letReadsWorkAgain(): void
    {
        new Filesystem()->remove($this->folder.'/pushed');
    }

    // To a full copy of the remote, because a missing address would fail the landing even without the check of the config.
    public function rewriteTheRemoteInTheMirror(): void
    {
        $elsewhere = $this->folder.'/elsewhere.git';
        $this->run(['clone', '--quiet', '--mirror', '--', $this->remote, $elsewhere], $this->folder);
        $this->run(['config', 'url.'.$elsewhere.'.insteadOf', $this->remote], $this->mirrors()->pathOf(self::PROJECT));
    }

    // The real push runs first, because a dropped connection loses only the report and not what the remote stored.
    public function loseTheAnswerOfThePush(): void
    {
        $this->interceptGit(sprintf(
            "if [ \"\$step\" = push ]; then %s \"\$@\" >/dev/null 2>&1; exit 128; fi\nexec %s \"\$@\"\n",
            escapeshellarg($this->realGit),
            escapeshellarg($this->realGit),
        ));
    }

    public function failThePushWithoutAnAnswer(): void
    {
        $this->interceptGit(sprintf("if [ \"\$step\" = push ]; then exit 128; fi\nexec %s \"\$@\"\n", escapeshellarg($this->realGit)));
    }

    // Ends any of the failures above, because a later delivery of the landing job finds the remote back.
    public function answerAgain(): void
    {
        $this->usePath($this->path);
    }

    // Fetched as a landing before this one did, because a mirror that lacks the commit answers without comparing it to main.
    public function fetchIntoTheMirror(string $branch): void
    {
        $this->run(['fetch', '--quiet', '--no-write-fetch-head', $this->remote, 'refs/heads/'.$branch], $this->mirrors()->pathOf(self::PROJECT));
    }

    // Main's own ref too, as an update of the mirror moves it, because a landing fetches main without it.
    public function updateMainInTheMirror(): void
    {
        $this->run(['fetch', '--quiet', '--no-write-fetch-head', $this->remote, '+refs/heads/main:refs/heads/main'], $this->mirrors()->pathOf(self::PROJECT));
    }

    // By the remote's own hook, because a forge's branch protection answers a push the same way.
    public function rejectPushes(): void
    {
        new Filesystem()->dumpFile($this->remote.'/hooks/pre-receive', "#!/bin/sh\nexit 1\n");
        chmod($this->remote.'/hooks/pre-receive', 0o755);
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

    // By git verify-commit on the remote against the public key alone, because Intakt's own check of a signature proves nothing about what others see.
    public function verifiedSignatureOf(string $revision): string
    {
        $signers = $this->folder.'/allowed-signers';
        file_put_contents($signers, 'orchestrator namespaces="git" '.file_get_contents($this->key.'.pub'));
        $process = new Process(['git', '-c', 'gpg.ssh.allowedSignersFile='.$signers, 'verify-commit', $revision], $this->remote);
        $process->mustRun();

        return $process->getErrorOutput();
    }

    public function remove(): void
    {
        $this->usePath($this->path);
        new Filesystem()->remove([$this->folder, $this->work->path]);
    }

    private function signedCommits(BranchGit $git): SignedCommits
    {
        return new SignedCommits($git, new SigningKey($this->key, new Filesystem(), new GuardedRun()));
    }

    private function publishedSigned(string $branch, string $path, string $content): string
    {
        $this->work->commitFile($path, $content);
        $this->run(['-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', '-c', 'gpg.format=ssh', '-c', 'user.signingkey='.$this->key, 'commit', '--quiet', '--amend', '--no-edit', '-S'], $this->work->path);
        $this->publish($branch);
        $this->work->checkout('main');

        return trim($this->run(['rev-parse', 'refs/heads/'.$branch], $this->work->path));
    }

    private function failReadsAfterThePushThatFollows(string $before): void
    {
        $marker = escapeshellarg($this->folder.'/pushed');
        $this->interceptGit(sprintf(
            "if [ \"\$step\" = ls-remote ] && [ -e %s ]; then exit 128; fi\nif [ \"\$step\" = push ]; then %s; %s \"\$@\"; status=\$?; touch %s; exit \$status; fi\nexec %s \"\$@\"\n",
            $marker,
            $before,
            escapeshellarg($this->realGit),
            $marker,
            escapeshellarg($this->realGit),
        ));
    }

    private function moveRightBefore(string $step, string $branch, string $commit): void
    {
        $this->interceptGit(sprintf(
            "if [ \"\$step\" = %s ]; then %s; fi\nexec %s \"\$@\"\n",
            $step,
            $this->moveCommand($branch, $commit),
            escapeshellarg($this->realGit),
        ));
    }

    private function moveCommand(string $branch, string $commit): string
    {
        return sprintf(
            '%s --git-dir=%s update-ref refs/heads/%s %s || exit 1',
            escapeshellarg($this->realGit),
            escapeshellarg($this->remote),
            escapeshellarg($branch),
            escapeshellarg($commit),
        );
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
