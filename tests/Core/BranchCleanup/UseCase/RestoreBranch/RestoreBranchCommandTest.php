<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\BranchCleanup\UseCase\RestoreBranch;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\BranchCleanup\UseCase\RestoreBranch\RestoreBranch;
use Intakt\Core\BranchCleanup\UseCase\RestoreBranch\RestoreBranchCommand;
use Intakt\Core\Disk\Contract\DiskSpace;
use Intakt\Core\Git\Contract\ArchivedBranch;
use Intakt\Core\Git\Contract\ArchivedHead;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BranchNotArchived;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MirroredHead;
use Intakt\Core\Git\Contract\NetworkGit;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\ArchiveBranch\MirrorBranchArchive;
use Intakt\Core\Git\UseCase\PushBranch\BranchGit;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\PushArchivedHead;
use Intakt\Core\Git\UseCase\PushBranch\PushLockName;
use Intakt\Core\Git\UseCase\UpdateMirror\UpdateMirror;
use Intakt\Plugin\Forge\Contract\BranchRestore;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalBranchRestore;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalForgeBranches;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalProjectBranches;
use Intakt\Tests\Core\Git\RecordingClock;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\Process;

// Against temporary repositories, with the real archive, the local forge and its git push, so the restore is proven end to end (owner decision 4 of 2026-11-24).
#[CoversClass(RestoreBranchCommand::class)]
#[CoversClass(RestoreBranch::class)]
#[UsesClass(ArchivedBranch::class)]
#[UsesClass(ArchivedHead::class)]
#[UsesClass(BranchGit::class)]
#[UsesClass(BranchHead::class)]
#[UsesClass(BranchNotArchived::class)]
#[UsesClass(BranchNotPushed::class)]
#[UsesClass(BranchRestore::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ForgeReadFailed::class)]
#[UsesClass(ForgeWriteFailed::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(GuardedRun::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(LocalBranchRestore::class)]
#[UsesClass(LocalForgeBranches::class)]
#[UsesClass(LocalProjectBranches::class)]
#[UsesClass(LocalRepository::class)]
#[UsesClass(MirrorBranchArchive::class)]
#[UsesClass(MirroredHead::class)]
#[UsesClass(Mirrors::class)]
#[UsesClass(NetworkGit::class)]
#[UsesClass(PushArchivedHead::class)]
#[UsesClass(PushLockName::class)]
#[UsesClass(UpdateMirror::class)]
final class RestoreBranchCommandTest extends TestCase
{
    private const string BRANCH = 'intakt/feature';

    private TemporaryRepository $repository;

    private LockFactory $locks;

    public function testTheRestoreCommandPushesTheNewestArchiveOfADeletedBranchBackToTheForge(): void
    {
        $this->repository->checkoutNewBranch(self::BRANCH);
        $older = $this->repository->commitFile('a.txt', "one\n");
        $this->archive('2026-11-24 09:30:05', $older);
        $newest = $this->repository->commitFile('a.txt', "two\n");
        $this->archive('2026-11-24 09:31:00', $newest);
        $this->repository->checkout('main');
        $this->repository->deleteBranch(self::BRANCH);
        $this->collectUnreferencedCommits();
        self::assertFalse($this->holds($newest));

        $tester = $this->whenTheCommandRuns('alpha', self::BRANCH);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame($newest, $this->repository->objectAt('refs/heads/'.self::BRANCH));
        self::assertSame(sprintf("restored %s at %s from refs/intakt/archive/20261124T093100Z/%s\n", self::BRANCH, $newest, self::BRANCH), $tester->getDisplay());
    }

    public function testTheRestoreCommandReportsBranchNotArchivedForABranchWithNoArchive(): void
    {
        $this->repository->checkoutNewBranch('intakt/other');
        $this->archive('2026-11-24 09:30:05', $this->repository->commitFile('a.txt', "one\n"), 'intakt/other');

        $tester = $this->whenTheCommandRuns('alpha', self::BRANCH);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The branch was not archived: the project "alpha" has no archive of the branch "intakt/feature"', $this->displayOnOneLine($tester));
    }

    public function testTheRestoreCommandRefusesABranchThatExistsAndLeavesItAtItsHead(): void
    {
        $this->repository->checkoutNewBranch(self::BRANCH);
        $this->archive('2026-11-24 09:30:05', $this->repository->commitFile('a.txt', "one\n"));
        $moved = $this->repository->commitFile('a.txt', "two\n");

        $tester = $this->whenTheCommandRuns('alpha', self::BRANCH);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The branch "intakt/feature" was not restored:', $this->displayOnOneLine($tester));
        self::assertSame($moved, $this->repository->objectAt('refs/heads/'.self::BRANCH));
    }

    public function testTheRestoreCommandReportsAProjectWhoseForgeNoWatchSectionNames(): void
    {
        $this->repository->checkoutNewBranch(self::BRANCH);
        $this->archive('2026-11-24 09:30:05', $this->repository->commitFile('a.txt', "one\n"));
        $this->repository->checkout('main');
        $this->repository->deleteBranch(self::BRANCH);

        $tester = $this->whenTheCommandRuns('alpha', self::BRANCH, []);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The project "alpha" has no watch section that names its forge.', $this->displayOnOneLine($tester));
        self::assertSame('', $this->git('branch', '--list', self::BRANCH));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('README.md', "base\n");
        $this->locks = new LockFactory(new InMemoryStore());
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
        new Filesystem()->remove([$this->repository->path.'-mirrors', $this->repository->path.'-archive']);
    }

    private function archive(string $moment, string $head, string $branch = self::BRANCH): void
    {
        $mirrors = new Mirrors($this->repository->path.'-mirrors');
        new UpdateMirror(new HardenedGit(), new NetworkGit(new RecordingClock(), new NullLogger()), new Filesystem(), $this->locks, $mirrors, self::createStub(DiskSpace::class))->update('alpha', $this->repository->path);
        $clock = new MockClock(new DateTimeImmutable($moment, new DateTimeZone('UTC')));
        $this->archiver($clock)->archive(new MirroredHead('alpha', new BranchHead($branch, $head)));
    }

    private function archiver(MockClock $clock = new MockClock()): MirrorBranchArchive
    {
        return new MirrorBranchArchive(new HardenedGit(), new Filesystem(), $this->locks, $clock, new Mirrors($this->repository->path.'-mirrors'), new Mirrors($this->repository->path.'-archive'));
    }

    // The reflogs too, because HEAD's reflog still names the commit and would keep it from being collected.
    private function collectUnreferencedCommits(): void
    {
        $this->git('reflog', 'expire', '--expire=now', '--all');
        $this->git('gc', '--quiet', '--prune=now');
    }

    private function holds(string $commit): bool
    {
        return 0 === new Process(['git', 'cat-file', '-e', $commit], $this->repository->path, ['GIT_DIR' => false, 'GIT_WORK_TREE' => false])->run();
    }

    /**
     * @param array<string, array{repository: string, base: string}>|null $projects
     */
    private function whenTheCommandRuns(string $project, string $branch, ?array $projects = null): CommandTester
    {
        $push = new PushArchivedHead(new BranchGit(new HardenedGit(), new GuardedRun()), $this->locks, new Mirrors($this->repository->path.'-archive'));
        $forges = [new LocalProjectBranches($projects ?? ['alpha' => ['repository' => $this->repository->path, 'base' => 'main']], $push)];
        $application = new Application();
        $application->addCommand(new RestoreBranchCommand(new RestoreBranch($this->archiver(), $forges)));
        $tester = new CommandTester($application->find('intakt:branches:restore'));
        $tester->execute(['project' => $project, 'branch' => $branch]);

        return $tester;
    }

    private function displayOnOneLine(CommandTester $tester): string
    {
        // The error block wraps at the terminal width, so where it breaks depends on the temporary path's length.
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function git(string ...$arguments): string
    {
        $process = new Process(['git', ...$arguments], $this->repository->path, ['GIT_DIR' => false, 'GIT_WORK_TREE' => false]);
        $process->mustRun();

        return trim($process->getOutput());
    }
}
