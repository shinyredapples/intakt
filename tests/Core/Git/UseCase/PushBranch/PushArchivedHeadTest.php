<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\PushBranch;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Disk\Contract\DiskSpace;
use Intakt\Core\Git\Contract\ArchivedBranch;
use Intakt\Core\Git\Contract\ArchivedHead;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MirroredHead;
use Intakt\Core\Git\Contract\NetworkGit;
use Intakt\Core\Git\Contract\RemoteCredential;
use Intakt\Core\Git\Contract\RemoteWrite;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\ProjectNameRefused;
use Intakt\Core\Git\UseCase\ArchiveBranch\MirrorBranchArchive;
use Intakt\Core\Git\UseCase\PushBranch\BranchGit;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\PushArchivedHead;
use Intakt\Core\Git\UseCase\PushBranch\PushLockName;
use Intakt\Core\Git\UseCase\UpdateMirror\UpdateMirror;
use Intakt\Tests\Core\Git\RecordingClock;
use Intakt\Tests\Core\Git\TemporaryRepository;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// A forge repository, its mirror and the archive in temporary folders, because a restore is only proven when git really collected the commit and the push brings it back.
#[CoversClass(PushArchivedHead::class)]
#[CoversClass(PushLockName::class)]
#[CoversClass(BranchGit::class)]
#[UsesClass(ArchivedBranch::class)]
#[UsesClass(ArchivedHead::class)]
#[UsesClass(BranchHead::class)]
#[UsesClass(BranchNotPushed::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(GuardedRun::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(MirroredHead::class)]
#[UsesClass(MirrorBranchArchive::class)]
#[UsesClass(Mirrors::class)]
#[UsesClass(NetworkGit::class)]
#[UsesClass(ProjectNameRefused::class)]
#[CoversClass(RemoteCredential::class)]
#[UsesClass(UpdateMirror::class)]
final class PushArchivedHeadTest extends TestCase
{
    private string $root;

    private TemporaryRepository $forge;

    private string $base;

    private string $topicHead;

    private LockFactory $locks;

    public function testABranchIsRestoredAfterTheForgeCollectedItsCommit(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        self::assertFalse($this->forgeHolds($this->topicHead));

        $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);

        self::assertSame($this->topicHead, $this->git($this->forge->path, 'rev-parse', 'refs/heads/topic'));
        self::assertSame('commit', $this->git($this->forge->path, 'cat-file', '-t', $this->topicHead));
    }

    public function testARestoreIsRefusedWhenTheBranchExistsAndTheBranchKeepsItsHead(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $this->git($this->forge->path, 'branch', 'topic', $this->base);

        $this->expectRefusal('The branch was not pushed: the branch topic exists on the remote, and a restore never overwrites a branch');
        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
        } finally {
            self::assertSame($this->base, $this->git($this->forge->path, 'rev-parse', 'refs/heads/topic'));
        }
    }

    public function testABranchMadeBetweenTheCheckAndThePushIsNotMovedEvenWhenTheRestoreWouldFastForwardIt(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $git = new ExecutableFinder()->find('git') ?? self::fail('git is not on PATH.');
        $programs = new ProgramOnPath();
        $programs->runFirstOn('git', 'push', sprintf('%s -C %s branch topic %s', escapeshellarg($git), escapeshellarg($this->forge->path), $this->base));

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
            self::fail('A branch made before the push must not be moved by it.');
        } catch (BranchNotPushed $refused) {
            self::assertStringStartsWith('The branch was not pushed: the remote refused the restore of topic (git push exited with ', $refused->getMessage());
        } finally {
            $programs->remove();
        }

        self::assertSame($this->base, $this->git($this->forge->path, 'rev-parse', 'refs/heads/topic'));
    }

    public function testABranchAnotherWriterMadeAtTheArchivedHeadDuringTheRestoreIsRefused(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $this->git($this->forge->path, 'fetch', '--quiet', $this->archivePath(), $this->topicHead);
        $git = new ExecutableFinder()->find('git') ?? self::fail('git is not on PATH.');
        $programs = new ProgramOnPath();
        $programs->runFirstOn('git', 'push', sprintf('%s -C %s update-ref refs/heads/topic %s', escapeshellarg($git), escapeshellarg($this->forge->path), $this->topicHead));

        try {
            $this->expectRefusal('The branch was not pushed: the push did not create the branch topic, so another writer made it during the restore');
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
        } finally {
            $programs->remove();
        }
    }

    public function testARefusalBeforeThePushSaysThatNothingWasWritten(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $this->git($this->forge->path, 'branch', 'topic', $this->base);

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
            self::fail('A branch that exists must not be restored over.');
        } catch (BranchNotPushed $refused) {
            self::assertSame(RemoteWrite::None, $refused->write);
        }
    }

    public function testAPushTheRemoteRefusesSaysThatAWriteIsUnknown(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $git = new ExecutableFinder()->find('git') ?? self::fail('git is not on PATH.');
        $programs = new ProgramOnPath();
        $programs->runFirstOn('git', 'push', sprintf('%s -C %s branch topic %s', escapeshellarg($git), escapeshellarg($this->forge->path), $this->base));

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
            self::fail('A branch made before the push must not be moved by it.');
        } catch (BranchNotPushed $refused) {
            self::assertSame(RemoteWrite::Unknown, $refused->write);
        } finally {
            $programs->remove();
        }
    }

    public function testAPushThatIsKilledSaysThatAWriteIsUnknownAndKeepsItsReason(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $programs = new ProgramOnPath();
        $programs->killOn('git', 'push');

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
            self::fail('A killed push must not count as a restore.');
        } catch (BranchNotPushed $stopped) {
            self::assertSame(RemoteWrite::Unknown, $stopped->write);
            self::assertSame($stopped->getPrevious()?->getMessage(), $stopped->getMessage());
            self::assertStringStartsWith('The branch was not pushed: ', $stopped->getMessage());
        } finally {
            $programs->remove();
        }
    }

    public function testAPushThatCouldNotBePreparedSaysThatNothingWasWritten(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $programs = new ProgramOnPath();
        // After the last call before the push, so only the push finds the attributes.
        $programs->runFirstOn('git', 'ls-remote', 'touch '.escapeshellarg($this->archivePath().'/info/attributes'));

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
            self::fail('A push that was never started must not count as a restore.');
        } catch (BranchNotPushed $refused) {
            self::assertSame(RemoteWrite::None, $refused->write);
            self::assertSame('', $this->git($this->forge->path, 'for-each-ref', 'refs/heads/topic'));
        } finally {
            $programs->remove();
        }
    }

    public function testAPushWhoseBranchCannotBeReadAfterwardsSaysThatTheBranchWasCreated(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $mark = escapeshellarg($this->root.'/read');
        $programs = new ProgramOnPath();
        $programs->runFirstOn('git', 'ls-remote', sprintf('test ! -e %s || exit 9; touch %s', $mark, $mark));

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
            self::fail('A push that cannot be confirmed must not count as a restore.');
        } catch (BranchNotPushed $unread) {
            self::assertSame(RemoteWrite::Created, $unread->write);
            self::assertSame('The branch was not pushed: git ls-remote failed with exit code 9', $unread->getMessage());
        } finally {
            $programs->remove();
        }

        self::assertSame($this->topicHead, $this->git($this->forge->path, 'rev-parse', 'refs/heads/topic'));
    }

    public function testNoRemoteIsInTheTraceOfAFailedReadAfterThePush(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $mark = escapeshellarg($this->root.'/read');
        $programs = new ProgramOnPath();
        $programs->runFirstOn('git', 'ls-remote', sprintf('test ! -e %s || exit 9; touch %s', $mark, $mark));
        $ignored = ini_set('zend.exception_ignore_args', '0');
        // A name only this call knows, because the test case's own properties are in the trace too.
        $remote = $this->root.'/token-in-the-address.git';
        symlink($this->forge->path, $remote);

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $remote);
            self::fail('A push that cannot be confirmed must not count as a restore.');
        } catch (BranchNotPushed $unread) {
            self::assertSame(RemoteWrite::Created, $unread->write);
            self::assertStringNotContainsString('token-in-the-address', print_r($unread->getTrace(), true));
            self::assertStringNotContainsString('token-in-the-address', print_r($unread->getPrevious()?->getTrace() ?? [], true));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
            $programs->remove();
        }
    }

    public function testNoRemoteIsInTheTraceOfAPushWhoseBranchAnotherWriterMade(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $this->git($this->forge->path, 'fetch', '--quiet', $this->archivePath(), $this->topicHead);
        $git = new ExecutableFinder()->find('git') ?? self::fail('git is not on PATH.');
        $programs = new ProgramOnPath();
        $programs->runFirstOn('git', 'push', sprintf('%s -C %s update-ref refs/heads/topic %s', escapeshellarg($git), escapeshellarg($this->forge->path), $this->topicHead));
        $ignored = ini_set('zend.exception_ignore_args', '0');
        // A name only this call knows, because the test case's own properties are in the trace too.
        $remote = $this->root.'/token-in-the-address.git';
        symlink($this->forge->path, $remote);

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $remote);
            self::fail('A branch another writer made must not count as a restore.');
        } catch (BranchNotPushed $refused) {
            self::assertSame('The branch was not pushed: the push did not create the branch topic, so another writer made it during the restore', $refused->getMessage());
            self::assertStringNotContainsString('token-in-the-address', print_r($refused->getTrace(), true));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
            $programs->remove();
        }
    }

    public function testAPushThatLandedOnAnotherHeadThanTheBranchShowsSaysThatTheBranchWasCreated(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $git = sprintf('%s -C %s', escapeshellarg(new ExecutableFinder()->find('git') ?? self::fail('git is not on PATH.')), escapeshellarg($this->forge->path));
        $mark = escapeshellarg($this->root.'/read');
        $programs = new ProgramOnPath();
        $programs->runFirstOn('git', 'ls-remote', sprintf('test ! -e %s || %s update-ref refs/heads/topic %s; touch %s', $mark, $git, $this->base, $mark));

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
            self::fail('A branch moved after the push must not count as a restore.');
        } catch (BranchNotPushed $moved) {
            self::assertSame(RemoteWrite::Created, $moved->write);
            self::assertSame('The branch was not pushed: the remote branch topic is not at the archived head after the push', $moved->getMessage());
        } finally {
            $programs->remove();
        }
    }

    public function testTheLockIsFreeAgainAfterARestoreThatLanded(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();

        $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);

        self::assertTrue($this->locks->createLock(PushLockName::of('alpha', 'topic'), autoRelease: false)->acquire(false));
    }

    public function testTheCredentialReachesEveryCallToTheRemoteAsAHeaderInItsEnvironmentAndNeverOnItsCommandLine(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $calls = $this->root.'/calls';
        $programs = new ProgramOnPath();
        // On "--", because only the calls to the remote end their options with it.
        $programs->runFirstOn('git', '--', sprintf('{ echo "$@"; env; echo "end of the call"; } >> %s', escapeshellarg($calls)));

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path, new RemoteCredential('x-access-token', 'held-for-the-push'));
        } finally {
            $programs->remove();
        }

        $recorded = explode("end of the call\n", (string) file_get_contents($calls), -1);
        self::assertSame(['ls-remote', 'push', 'ls-remote'], array_map(static fn (string $call): string => 1 === preg_match('/ (ls-remote|push) /', $call, $command) ? $command[1] : $call, $recorded));
        foreach ($recorded as $call) {
            self::assertStringNotContainsString('held-for-the-push', $call);
            self::assertStringContainsString('=Authorization: Basic '.base64_encode('x-access-token:held-for-the-push'), $call);
            self::assertStringContainsString('=http.extraHeader', $call);
        }
    }

    public function testNoCredentialOfTheRemoteIsInTheTraceOfARefusedRestore(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $remote = 'https://x-access-token:in-the-address@example.invalid/acme/widgets.git';
        $this->git($this->archivePath(), 'config', 'url.file:///nowhere.insteadOf', $remote);
        $ignored = ini_set('zend.exception_ignore_args', '0');

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $remote, new RemoteCredential('x-access-token', 'held-for-the-push'));
            self::fail('A rewritten remote must not be pushed to.');
        } catch (BranchNotPushed $refused) {
            $trace = print_r($refused->getTrace(), true);
            self::assertStringNotContainsString('in-the-address', $trace);
            self::assertStringNotContainsString('held-for-the-push', $trace);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }
    }

    public function testAnAbbreviatedIdOfACommitInASha256ArchiveIsRefusedBeforeAnythingIsPushed(): void
    {
        $forge = new TemporaryRepository('sha256');
        $forge->commitFile('a.txt', 'one');
        $forge->checkoutNewBranch('topic');
        $head = $forge->commitFile('b.txt', 'two');
        $forge->checkout('main');
        $this->git($forge->path, 'clone', '--quiet', '--bare', $forge->path, $this->archivePath());
        $forge->deleteBranch('topic');

        try {
            $this->expectRefusal(sprintf('The branch was not pushed: %s is no full commit id of the archive', substr($head, 0, 40)));
            $this->restorer()->push($this->head('topic', substr($head, 0, 40)), $forge->path);
        } finally {
            self::assertSame('', $this->git($forge->path, 'branch', '--list', 'topic'));
            $forge->remove();
        }
    }

    public function testARestoreIsRefusedWhileAPushOfTheSameBranchHoldsItsLock(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $held = $this->locks->createLock(PushLockName::of('alpha', 'topic'), autoRelease: false);
        $held->acquire(false);

        $this->expectRefusal('The branch was not pushed: another push of this branch is running');
        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
        } finally {
            self::assertSame('', $this->git($this->forge->path, 'branch', '--list', 'topic'));
        }
    }

    public function testARestoreIsRefusedWhenTheArchivesConfigRewritesTheRemote(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $elsewhere = new TemporaryRepository();
        $this->git($this->archivePath(), 'config', 'url.'.$elsewhere->path.'.insteadOf', $this->forge->path);

        try {
            $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);
            self::fail('A rewritten remote must not be pushed to.');
        } catch (BranchNotPushed $refused) {
            self::assertStringContainsString('rewrites the remote\'s address', $refused->getMessage());
        } finally {
            $elsewhere->remove();
        }

        self::assertSame('', $this->git($this->forge->path, 'branch', '--list', 'topic'));
    }

    public function testACommitTheArchiveDoesNotHoldIsNotPushed(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $unarchived = $this->forge->commitFile('c.txt', 'three');

        $this->expectRefusal('The branch was not pushed: git cat-file failed');

        $this->restorer()->push($this->head('topic', $unarchived), $this->forge->path);
    }

    public function testATreeTheArchiveHoldsIsNotPushedAsABranchHead(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $tree = $this->git($this->archivePath(), 'rev-parse', $this->topicHead.'^{tree}');

        $this->expectRefusal('The branch was not pushed: the archive holds no commit '.$tree);

        $this->restorer()->push($this->head('topic', $tree), $this->forge->path);
    }

    public function testABranchNameGitRefusesIsNotPushed(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();

        $this->expectRefusal('The branch was not pushed: git check-ref-format failed');

        $this->restorer()->push($this->head('topic..old', $this->topicHead), $this->forge->path);
    }

    public function testABranchNameWithANulByteIsRefusedBeforeAnyGitCallOrLock(): void
    {
        $this->expectMalformedNameRefused("topic\0old", 'The branch was not pushed: the branch name holds a NUL byte');
    }

    public function testABranchNameThatIsNotValidUtf8IsRefusedBeforeAnyGitCallOrLock(): void
    {
        $this->expectMalformedNameRefused("topic-\xff", 'The branch was not pushed: the branch name is not valid UTF-8');
    }

    public function testNoTagOfTheArchiveRidesAlongWhenTheArchiveFollowsTags(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $this->git($this->archivePath(), '-c', 'user.name=Intakt', '-c', 'user.email=intakt@example.invalid', 'tag', '-a', '-m', 'release', 'v1', $this->topicHead);
        $this->git($this->archivePath(), 'config', 'push.followTags', 'true');

        $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);

        self::assertSame('refs/heads/main'."\n".'refs/heads/topic', $this->git($this->forge->path, 'for-each-ref', '--format=%(refname)', 'refs/'));
    }

    public function testARestoreIsNotSignedWhenTheArchiveSignsItsPushes(): void
    {
        $this->archiveTopicAndDeleteItOnTheForge();
        $this->git($this->archivePath(), 'config', 'push.gpgSign', 'true');

        $this->restorer()->push($this->head('topic', $this->topicHead), $this->forge->path);

        self::assertSame($this->topicHead, $this->git($this->forge->path, 'rev-parse', 'refs/heads/topic'));
    }

    public function testAProjectNameThatLeavesTheArchiveFolderIsNotPushed(): void
    {
        $this->expectException(BranchNotPushed::class);

        $this->restorer()->push(new ArchivedHead('../alpha', new BranchHead('topic', $this->topicHead)), $this->forge->path);
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-restore-'.bin2hex(random_bytes(6));
        $this->locks = new LockFactory(new InMemoryStore());
        $this->forge = new TemporaryRepository();
        $this->base = $this->forge->commitFile('a.txt', 'one');
        $this->forge->checkoutNewBranch('topic');
        $this->topicHead = $this->forge->commitFile('b.txt', 'two');
        $this->forge->checkout('main');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
        $this->forge->remove();
    }

    private function archiveTopicAndDeleteItOnTheForge(): void
    {
        new UpdateMirror(new HardenedGit(), new NetworkGit(new RecordingClock(), new NullLogger()), new Filesystem(), $this->locks, new Mirrors($this->root.'/mirrors'), self::createStub(DiskSpace::class))->update('alpha', $this->forge->path);
        $clock = new MockClock(new DateTimeImmutable('2026-11-24 09:30:05', new DateTimeZone('UTC')));
        new MirrorBranchArchive(new HardenedGit(), new Filesystem(), $this->locks, $clock, new Mirrors($this->root.'/mirrors'), new Mirrors($this->root.'/archive'))
            ->archive(new MirroredHead('alpha', new BranchHead('topic', $this->topicHead)));

        $this->forge->deleteBranch('topic');
        // The reflogs too, because HEAD's reflog still names the commit and would keep it from being collected.
        $this->git($this->forge->path, 'reflog', 'expire', '--expire=now', '--all');
        $this->git($this->forge->path, 'gc', '--quiet', '--prune=now');
    }

    private function forgeHolds(string $commit): bool
    {
        return 0 === new Process(['git', 'cat-file', '-e', $commit], $this->forge->path, ['GIT_DIR' => false, 'GIT_WORK_TREE' => false])->run();
    }

    private function restorer(): PushArchivedHead
    {
        return new PushArchivedHead(new BranchGit(new HardenedGit(), new GuardedRun()), $this->locks, new Mirrors($this->root.'/archive'));
    }

    private function head(string $branch, string $commit): ArchivedHead
    {
        return new ArchivedHead('alpha', new BranchHead($branch, $commit));
    }

    private function expectRefusal(string $message): void
    {
        $this->expectExceptionObject(new BranchNotPushed($message));
    }

    // No archive exists, so any git call would fail with its own message, and the lock store fails on every call, so a computed lock name would too.
    private function expectMalformedNameRefused(string $branch, string $message): void
    {
        $locks = self::createStub(LockFactory::class);
        $locks->method('createLock')->willThrowException(new LogicException('The lock name was computed.'));

        try {
            new PushArchivedHead(new BranchGit(new HardenedGit(), new GuardedRun()), $locks, new Mirrors($this->root.'/archive'))->push($this->head($branch, $this->topicHead), $this->forge->path);
            self::fail('The branch name was not refused.');
        } catch (BranchNotPushed $refused) {
            self::assertSame($message, $refused->getMessage());
            self::assertSame(RemoteWrite::None, $refused->write);
        }
    }

    private function archivePath(): string
    {
        return $this->root.'/archive/alpha.git';
    }

    private function git(string $directory, string ...$arguments): string
    {
        $process = new Process(['git', ...$arguments], $directory, ['GIT_DIR' => false, 'GIT_WORK_TREE' => false]);
        $process->mustRun();

        return trim($process->getOutput());
    }
}
