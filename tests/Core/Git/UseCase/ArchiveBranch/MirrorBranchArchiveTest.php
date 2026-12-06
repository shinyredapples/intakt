<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\ArchiveBranch;

use Intakt\Core\Disk\Contract\DiskSpace;
use Intakt\Core\Git\Contract\ArchivedBranch;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BranchNotArchived;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MirroredHead;
use Intakt\Core\Git\Contract\NetworkGit;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\ProjectNameRefused;
use Intakt\Core\Git\UseCase\ArchiveBranch\DeleteBranchAfterArchive;
use Intakt\Core\Git\UseCase\ArchiveBranch\MirrorBranchArchive;
use Intakt\Core\Git\UseCase\UpdateMirror\UpdateMirror;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Tests\Core\Git\RecordingClock;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\Process;

#[CoversClass(MirrorBranchArchive::class)]
#[CoversClass(DeleteBranchAfterArchive::class)]
#[CoversClass(BranchNotArchived::class)]
#[UsesClass(ArchivedBranch::class)]
#[UsesClass(BranchHead::class)]
#[UsesClass(MirroredHead::class)]
#[UsesClass(Mirrors::class)]
#[UsesClass(ProjectNameRefused::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(NetworkGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(UpdateMirror::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ForgeBranch::class)]
final class MirrorBranchArchiveTest extends TestCase
{
    private string $root;

    private TemporaryRepository $remote;

    private string $topicHead;

    public function testAnArchivedBranchHeadIsKeptUnderAUtcMomentAndTheBranchName(): void
    {
        $this->mirror();

        $archived = $this->archiver()->archive($this->head('topic', $this->topicHead));

        self::assertSame('refs/intakt/archive/20261124T093005Z/topic', $archived->ref);
        self::assertSame($this->topicHead, $this->git($this->archivePath(), 'rev-parse', $archived->ref));
        self::assertSame('2026-11-24T09:30:05+00:00', $archived->archivedAt->format('c'));
    }

    public function testAnArchiveIsStillListedAfterTheMirrorWasRemovedAndClonedAgain(): void
    {
        $this->mirror();
        $archived = $this->archiver()->archive($this->head('topic', $this->topicHead));
        new Filesystem()->remove($this->root.'/mirrors');
        $this->remote->deleteBranch('topic');

        $this->mirror();

        self::assertSame('', $this->git($this->root.'/mirrors/alpha.git', 'branch', '--list', 'topic'));
        self::assertSame($archived->ref, $this->git($this->archivePath(), 'for-each-ref', '--format=%(refname)', 'refs/intakt/archive/'));
        self::assertSame($this->topicHead, $this->git($this->archivePath(), 'rev-parse', $archived->ref));
        self::assertSame('commit', $this->git($this->archivePath(), 'cat-file', '-t', $this->topicHead));
    }

    public function testARefShapedLikeAnArchiveOnTheRemoteIsNotSeenInTheArchive(): void
    {
        $this->git($this->remote->path, 'update-ref', 'refs/intakt/archive/20200101T000000Z/old', $this->topicHead);
        $this->mirror();

        $archived = $this->archiver()->archive($this->head('topic', $this->topicHead));

        self::assertSame($archived->ref, $this->git($this->archivePath(), 'for-each-ref', '--format=%(refname)', 'refs/intakt/archive/'));
    }

    public function testTheArchiveLivesOutsideTheMirrorAndHoldsNoRemote(): void
    {
        $this->mirror();

        $this->archiver()->archive($this->head('topic', $this->topicHead));

        self::assertStringNotContainsString('[remote', (string) file_get_contents($this->archivePath().'/config'));
        self::assertSame('', $this->git($this->root.'/mirrors/alpha.git', 'for-each-ref', 'refs/intakt/'));
    }

    public function testAHeadTheMirrorDoesNotHoldIsNotArchived(): void
    {
        $this->mirror();

        try {
            $this->archiver()->archive($this->head('topic', str_repeat('a', 40)));
            self::fail('The head is not in the mirror.');
        } catch (BranchNotArchived) {
            self::assertSame('', $this->git($this->archivePath(), 'for-each-ref', 'refs/intakt/'));
        }
    }

    public function testAProjectWithoutAMirrorIsNotArchived(): void
    {
        $this->expectException(BranchNotArchived::class);

        $this->archiver()->archive($this->head('topic', $this->topicHead));
    }

    public function testAProjectNameThatLeavesTheArchiveDirectoryIsRefused(): void
    {
        $this->expectException(BranchNotArchived::class);

        $this->archiver()->archive(new MirroredHead('../escape', new BranchHead('topic', $this->topicHead)));
    }

    public function testTwoHeadsOfOneBranchArchivedInTheSameSecondKeepDistinctRefs(): void
    {
        $this->mirror();
        $first = $this->archiver()->archive($this->head('topic', $this->topicHead));

        $second = $this->archiver()->archive($this->head('topic', $this->remote->objectAt('main')));

        self::assertNotSame($first->ref, $second->ref);
        self::assertSame($this->topicHead, $this->git($this->archivePath(), 'rev-parse', $first->ref));
        self::assertSame($this->remote->objectAt('main'), $this->git($this->archivePath(), 'rev-parse', $second->ref));
    }

    public function testTheSameHeadArchivedTwiceInOneSecondKeepsItsRef(): void
    {
        $this->mirror();
        $first = $this->archiver()->archive($this->head('topic', $this->topicHead));

        $again = $this->archiver()->archive($this->head('topic', $this->topicHead));

        self::assertSame($first->ref, $again->ref);
    }

    public function testATreeIsNotArchivedAndLeavesNoArchiveRef(): void
    {
        $this->mirror();
        $tree = $this->git($this->root.'/mirrors/alpha.git', 'rev-parse', $this->topicHead.'^{tree}');

        try {
            $this->archiver()->archive($this->head('topic', $tree));
            self::fail('A tree is not a branch head.');
        } catch (BranchNotArchived) {
            self::assertSame('', $this->git($this->archivePath(), 'for-each-ref'));
        }
    }

    public function testAnAnnotatedTagLeavesNoArchiveRef(): void
    {
        $this->git($this->remote->path, '-c', 'user.name=a', '-c', 'user.email=a@example.com', 'tag', '-a', 'v1', '-m', 'v1', $this->topicHead);
        $tag = $this->git($this->remote->path, 'rev-parse', 'v1');
        $this->mirror();

        try {
            $this->archiver()->archive($this->head('topic', $tag));
            self::fail('A tag is not a branch head.');
        } catch (BranchNotArchived) {
            self::assertSame('', $this->git($this->archivePath(), 'for-each-ref', 'refs/intakt/'));
        }
    }

    public function testANestedBranchArchivedInTheSameSecondIsKept(): void
    {
        $this->mirror();
        $archiver = $this->archiver();
        $archiver->archive($this->head('topic', $this->topicHead));

        $child = $archiver->archive($this->head('topic/child', $this->remote->objectAt('main')));

        self::assertSame($this->remote->objectAt('main'), $this->git($this->archivePath(), 'rev-parse', $child->ref));
    }

    public function testAMirrorWithRepositoryAttributesAddedLaterIsRefused(): void
    {
        $this->mirror();
        $archiver = $this->archiver();
        $archiver->archive($this->head('topic', $this->topicHead));
        new Filesystem()->dumpFile($this->root.'/mirrors/alpha.git/info/attributes', "* text\n");

        $this->expectException(BranchNotArchived::class);

        $archiver->archive($this->head('other', $this->topicHead));
    }

    public function testAMirrorWithRepositoryAttributesIsReportedAsNotArchived(): void
    {
        $this->mirror();
        new Filesystem()->dumpFile($this->root.'/mirrors/alpha.git/info/attributes', "* text\n");

        $this->expectException(BranchNotArchived::class);

        $this->archiver()->archive($this->head('topic', $this->topicHead));
    }

    public function testAFailedArchiveDeletesNothing(): void
    {
        $this->mirror();
        $forge = $this->createMock(ForgeBranches::class);
        $forge->expects(self::never())->method('delete');
        $branch = new ForgeBranch('topic', new CommitId(str_repeat('a', 40)), false, false, false);

        try {
            new DeleteBranchAfterArchive($this->archiver(), $forge)->delete('alpha', $branch);
            self::fail('The head is not in the mirror.');
        } catch (BranchNotArchived) {
            self::assertSame('', $this->git($this->archivePath(), 'for-each-ref', 'refs/intakt/'));
        }
    }

    public function testABranchIsDeletedOnlyAfterItsArchiveRefExists(): void
    {
        $this->mirror();
        $archive = $this->archivePath();
        $seen = [];
        $forge = $this->createMock(ForgeBranches::class);
        $forge->expects(self::once())->method('delete')->willReturnCallback(function () use ($archive, &$seen): void {
            $seen = explode("\n", $this->git($archive, 'for-each-ref', '--format=%(refname)', 'refs/intakt/archive/'));
        });
        $branch = new ForgeBranch('topic', new CommitId($this->topicHead), false, false, false);

        $archived = new DeleteBranchAfterArchive($this->archiver(), $forge)->delete('alpha', $branch);

        self::assertSame([$archived->ref], $seen);
    }

    public function testTheNewestArchiveOfABranchIsFoundAmongOlderOnesAndCountedClashes(): void
    {
        $this->mirror();
        $main = $this->remote->objectAt('main');
        $this->archiver()->archive($this->head('topic', $this->topicHead));
        $this->archiverAt('2026-11-24 09:30:07')->archive($this->head('topic', $main));
        $this->git($this->archivePath(), 'update-ref', 'refs/intakt/archive/20261124T093007Z-9/topic', $this->topicHead);
        $this->git($this->archivePath(), 'update-ref', 'refs/intakt/archive/20261124T093007Z-10/topic', $main);
        $this->git($this->archivePath(), 'update-ref', 'refs/intakt/archive/20261124T093006Z-12/topic', $this->topicHead);

        $newest = $this->archiver()->newestOf('alpha', 'topic');

        self::assertSame('refs/intakt/archive/20261124T093007Z-10/topic', $newest->ref);
        self::assertSame($main, $newest->head->commit);
        self::assertSame('topic', $newest->head->branch);
        self::assertSame('2026-11-24T09:30:07+00:00', $newest->archivedAt->format('c'));
    }

    public function testAnArchiveOfABranchNestedBelowAnotherNameIsNotTakenForThatBranch(): void
    {
        $this->mirror();
        $this->archiver()->archive($this->head('topic', $this->topicHead));
        $this->archiverAt('2026-11-24 09:30:09')->archive($this->head('topic/child', $this->remote->objectAt('main')));

        $newest = $this->archiver()->newestOf('alpha', 'topic');

        self::assertSame('refs/intakt/archive/20261124T093005Z/topic', $newest->ref);
        self::assertSame($this->topicHead, $newest->head->commit);
        self::assertSame('refs/intakt/archive/20261124T093009Z/topic/child', $this->archiver()->newestOf('alpha', 'topic/child')->ref);
    }

    public function testABranchWithNoArchiveIsReportedAsNotArchived(): void
    {
        $this->mirror();
        $this->archiver()->archive($this->head('topic', $this->topicHead));

        try {
            $this->archiver()->newestOf('alpha', 'top');
            self::fail('The branch "top" was never archived.');
        } catch (BranchNotArchived $notArchived) {
            self::assertSame('The branch was not archived: the project "alpha" has no archive of the branch "top"', $notArchived->getMessage());
        }
    }

    public function testAnArchiveRefWithAnImpossibleMomentIsNotTakenForAnArchive(): void
    {
        $this->mirror();
        $this->archiver()->archive($this->head('topic', $this->topicHead));
        $this->git($this->archivePath(), 'update-ref', 'refs/intakt/archive/20261305T202020Z/other', $this->topicHead);

        $this->expectException(BranchNotArchived::class);

        $this->archiver()->newestOf('alpha', 'other');
    }

    public function testAProjectWithNoArchiveRepositoryIsReportedAsNotArchived(): void
    {
        try {
            $this->archiver()->newestOf('alpha', 'topic');
            self::fail('The project has no archive repository.');
        } catch (BranchNotArchived $notArchived) {
            self::assertSame('The branch was not archived: the project "alpha" has no branch archive', $notArchived->getMessage());
        }
    }

    public function testAProjectNameThatLeavesTheArchiveDirectoryFindsNoArchive(): void
    {
        $this->expectException(BranchNotArchived::class);

        $this->archiver()->newestOf('../escape', 'topic');
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-archive-'.bin2hex(random_bytes(6));
        $this->remote = new TemporaryRepository();
        $this->remote->commitFile('a.txt', 'one');
        $this->remote->checkoutNewBranch('topic');
        $this->topicHead = $this->remote->commitFile('b.txt', 'two');
        $this->remote->checkout('main');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
        $this->remote->remove();
    }

    private function mirror(): void
    {
        $network = new NetworkGit(new RecordingClock(), new NullLogger());
        new UpdateMirror(new HardenedGit(), $network, new Filesystem(), new LockFactory(new InMemoryStore()), new Mirrors($this->root.'/mirrors'), self::createStub(DiskSpace::class))->update('alpha', $this->remote->path);
    }

    private function archiver(): MirrorBranchArchive
    {
        return $this->archiverAt('2026-11-24 09:30:05');
    }

    private function archiverAt(string $moment): MirrorBranchArchive
    {
        $clock = new MockClock($moment, 'UTC');

        return new MirrorBranchArchive(new HardenedGit(), new Filesystem(), new LockFactory(new InMemoryStore()), $clock, new Mirrors($this->root.'/mirrors'), new Mirrors($this->root.'/archive'));
    }

    private function head(string $branch, string $commit): MirroredHead
    {
        return new MirroredHead('alpha', new BranchHead($branch, $commit));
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
