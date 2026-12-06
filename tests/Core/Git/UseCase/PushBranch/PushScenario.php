<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\PushBranch;

use Intakt\Core\Git\Contract\BranchPushRequest;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\UseCase\PushBranch\BranchGit;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\PushBranch;
use Intakt\Core\Git\UseCase\PushBranch\PushRecords;
use Intakt\Core\Git\UseCase\PushBranch\SignedCommits;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Plugin\Forge\Contract\ChangeOpening;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Tests\Core\Git\TemporaryRepository;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\Process;

// A project repository (main with one commit, the task branch with two), an empty bare remote and a throwaway signing key, because a push needs all three and each test wants its own.
final readonly class PushScenario
{
    public const string BRANCH = 'task';

    public TemporaryRepository $repository;
    public string $remote;
    public string $key;
    public RecordingLedger $ledger;
    public RecordingChangeOpening $changes;
    public string $head;
    public LockFactory $locks;
    public RememberedCheckResults $checks;
    private string $folder;

    public function __construct()
    {
        $this->folder = sys_get_temp_dir().'/intakt-push-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->remote = $this->folder.'/remote.git';
        $this->key = self::generateKey($this->folder.'/orchestrator');
        $this->ledger = new RecordingLedger();
        $this->changes = new RecordingChangeOpening();
        // One store for every PushBranch of the scenario, because a test holds the lock a push takes to show what waits for it.
        $this->locks = new LockFactory(new InMemoryStore());
        $this->checks = new RememberedCheckResults();

        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('a.txt', "one\n");
        $this->repository->checkoutNewBranch(self::BRANCH);
        $this->repository->commitFile('b.txt', "two\n");
        $this->head = $this->repository->commitFile('c.txt', "three\n");
        $this->repository->checkout('main');

        $this->run(['init', '--quiet', '--bare', '--initial-branch=main', $this->remote], $this->folder);
        $this->run(['push', '--quiet', $this->remote, 'main'], $this->repository->path);
    }

    public static function generateKey(string $file, string $type = 'ed25519'): string
    {
        $process = new Process(['ssh-keygen', '-q', '-t', $type, '-N', '', '-C', 'test', '-f', $file]);
        $process->mustRun();

        return $file;
    }

    public function gitDirectory(): string
    {
        return $this->repository->path.'/.git';
    }

    public function request(?string $base = null, ?string $head = null): BranchPushRequest
    {
        return new BranchPushRequest('widgets', $this->gitDirectory(), $this->remote, self::BRANCH, new AcceptedHandBack($base, $head ?? $this->head, 0), new ChangeText('Add the files', 'Evidence: tests pass.'));
    }

    public function requestOfProject(string $project, string $remote): BranchPushRequest
    {
        return new BranchPushRequest($project, $this->gitDirectory(), $remote, self::BRANCH, new AcceptedHandBack(null, $this->head, 0), new ChangeText('Add the files', 'Evidence: tests pass.'));
    }

    // The same commits with other words, because a rework can correct the pull request text alone.
    public function withText(BranchPushRequest $request, ChangeText $text): BranchPushRequest
    {
        return new BranchPushRequest($request->project, $request->repository, $request->remote, $request->branch, $request->accepted, $text);
    }

    // A second project's remote holding the same main, because two projects can share history and name their task branches alike.
    public function otherRemote(): string
    {
        $remote = $this->folder.'/other.git';
        $this->run(['init', '--quiet', '--bare', '--initial-branch=main', $remote], $this->folder);
        $this->run(['push', '--quiet', $remote, 'main'], $this->repository->path);

        return $remote;
    }

    // A url.<base>.<kind> rewrite in the repository's own config, because git applies it to the remote before every read and push.
    public function rewriteInTheRepository(string $kind, string $prefix, string $replacement): void
    {
        $this->run(['config', '--file', $this->gitDirectory().'/config', 'url.'.$replacement.'.'.$kind, $prefix], $this->folder);
    }

    // A remote section named like a remote string, because git push takes the string as that remote's name and pushes to the section's address.
    public function remoteSectionInTheRepository(string $name, string $key, string $value): void
    {
        $this->run(['config', '--file', $this->gitDirectory().'/config', 'remote.'.$name.'.'.$key, $value], $this->folder);
    }

    public function push(?SigningKey $key = null): PushBranch
    {
        $git = new BranchGit(new HardenedGit(), new GuardedRun());

        return new PushBranch($git, new SignedCommits($git, $key ?? $this->signingKey($this->key)), new PushRecords($this->ledger), $this->changes, $this->locks, $this->checks);
    }

    // Through another lock store than the in-memory one, because a store can fail where memory cannot.
    public function pushWithLockStore(PersistingStoreInterface $store, ?SigningKey $key = null): PushBranch
    {
        $git = new BranchGit(new HardenedGit(), new GuardedRun());

        return new PushBranch($git, new SignedCommits($git, $key ?? $this->signingKey($this->key)), new PushRecords($this->ledger), $this->changes, new LockFactory($store), $this->checks);
    }

    // Through another forge than the recording one, because a test of the real opener must see what it lets through.
    public function pushThrough(ChangeOpening $changes, ?Ledger $ledger = null): PushBranch
    {
        $git = new BranchGit(new HardenedGit(), new GuardedRun());

        return new PushBranch($git, new SignedCommits($git, $this->signingKey($this->key)), new PushRecords($ledger ?? $this->ledger), $changes, new LockFactory(new InMemoryStore()), $this->checks);
    }

    public function signingKey(string $file): SigningKey
    {
        return new SigningKey($file, new Filesystem(), new GuardedRun());
    }

    public function signedCommits(?string $key = null): SignedCommits
    {
        return new SignedCommits(new BranchGit(new HardenedGit(), new GuardedRun()), $this->signingKey($key ?? $this->key));
    }

    public function remoteTip(?string $remote = null): ?string
    {
        $listed = $this->run(['ls-remote', $remote ?? $this->remote, 'refs/heads/'.self::BRANCH], $this->folder);

        foreach (explode("\n", $listed) as $line) {
            if (str_ends_with($line, "\trefs/heads/".self::BRANCH)) {
                return explode("\t", $line)[0];
            }
        }

        return null;
    }

    // A ref whose name ends in the task branch's own, because git's ls-remote pattern matches the tail of every ref name.
    public function pushDecoyRef(string $commit): void
    {
        $this->run(['push', '--quiet', $this->remote, $commit.':refs/heads/a/refs/heads/'.self::BRANCH], $this->repository->path);
    }

    // Git's own verdict on each pushed commit against this one key, because an outside reader sees nothing else.
    public function signatureMarks(?string $remote = null): string
    {
        $signers = $this->folder.'/allowed';
        file_put_contents($signers, 'orchestrator namespaces="git" '.implode(' ', array_slice(explode(' ', (string) file_get_contents($this->key.'.pub')), 0, 2))."\n");

        return $this->run(['-c', 'gpg.format=ssh', '-c', 'gpg.ssh.allowedSignersFile='.$signers, 'log', '--format=%G? %H', 'main..'.self::BRANCH], $remote ?? $this->remote);
    }

    // A repository as the local git forge serves it, a clone with its work tree on main, because the owner works in it.
    public function localGitForge(): string
    {
        $forge = $this->folder.'/forge';
        $this->run(['clone', '--quiet', '--single-branch', '--branch', 'main', $this->repository->path, $forge], $this->folder);

        return $forge;
    }

    // A second work tree of the forge on the task branch before it exists, because git refuses a push into the branch any work tree has checked out; not the forge's own work tree, whose HEAD names the default branch the push checks.
    public function checkOutTheBranchIn(string $forge): void
    {
        $this->run(['worktree', 'add', '--quiet', '--orphan', '-b', self::BRANCH, $forge.'-'.self::BRANCH], $forge);
    }

    // A hook that names the forge's path in its refusal, because a forge's own error output must never reach the recorded reason.
    public function refuseWithAHookIn(string $forge): void
    {
        $hook = $forge.'/.git/hooks/pre-receive';
        new Filesystem()->dumpFile($hook, "#!/bin/sh\necho \"refused by the forge at {$forge}\" >&2\nexit 1\n");
        chmod($hook, 0o755);
    }

    // The task branch's work tree gone, so no work tree of the forge has the branch checked out any more.
    public function leaveTheBranchIn(string $forge): void
    {
        $this->run(['worktree', 'remove', '--force', $forge.'-'.self::BRANCH], $forge);
    }

    // Another writer's commit on the remote branch, because a second builder or a person can leave one there.
    public function pushOtherCommit(): string
    {
        $other = new TemporaryRepository();
        $other->commitFile('other.txt', "other\n");
        $this->run(['push', '--quiet', $this->remote, 'main:refs/heads/'.self::BRANCH, '--force'], $other->path);
        $tip = $other->objectAt('HEAD');
        $other->remove();

        return $tip;
    }

    // The builder's next commit on the task branch, because a rework hands back a head on top of the pushed one.
    public function commitOnTheBranch(string $path, string $content): string
    {
        $this->repository->checkout(self::BRANCH);
        $head = $this->repository->commitFile($path, $content);
        $this->repository->checkout('main');

        return $head;
    }

    // A branch at main's tip that the remote names as its default, because a project can rename or replace its default branch on the forge.
    public function makeTheRemotesDefault(string $branch): void
    {
        $this->run(['push', '--quiet', $this->remote, 'main:refs/heads/'.$branch], $this->repository->path);
        $this->run(['symbolic-ref', 'HEAD', 'refs/heads/'.$branch], $this->remote);
    }

    // Moved like this, because the next mirror update points the mirror's HEAD at the remote's new default branch.
    public function makeTheMirrorsMain(string $branch): void
    {
        $this->run(['branch', '--force', $branch, 'main'], $this->repository->path);
        $this->run(['symbolic-ref', 'HEAD', 'refs/heads/'.$branch], $this->repository->path);
    }

    // A remote whose HEAD is detached, because git advertises then a commit and no branch.
    public function detachTheRemotesHead(): void
    {
        $this->run(['update-ref', '--no-deref', 'HEAD', $this->run(['rev-parse', 'main'], $this->remote)], $this->remote);
    }

    // The remote branch set to a commit of the mirror, because a writer can leave a commit there that the new head does not build on.
    public function pushToTheBranch(string $commit): void
    {
        $this->run(['push', '--quiet', '--force', $this->remote, $commit.':refs/heads/'.self::BRANCH], $this->repository->path);
    }

    public function deleteRemoteBranch(): void
    {
        $this->run(['update-ref', '-d', 'refs/heads/'.self::BRANCH], $this->remote);
    }

    public function remove(): void
    {
        $this->repository->remove();
        new Filesystem()->remove($this->folder);
    }

    /**
     * @param list<string> $arguments
     */
    private function run(array $arguments, string $directory): string
    {
        $process = new Process(['git', ...$arguments], $directory, ['GIT_DIR' => false, 'GIT_WORK_TREE' => false]);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException($process->getErrorOutput());
        }

        return trim($process->getOutput());
    }
}
