<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\ListProtectedChanges;

use Intakt\Core\Git\Contract\ApprovalFloor;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\FloorHit;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Domain\ApprovalFloors;
use Intakt\Core\Git\Domain\ChangedPath;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\ProjectNameRefused;
use Intakt\Core\Git\Domain\ProtectedPathRefused;
use Intakt\Core\Git\Domain\ProtectedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\CommitNameRefused;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ListProtectedChanges;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ProtectedHeadsOfMirrors;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ProtectedHeadsOfMirrors::class)]
#[CoversClass(ListProtectedChanges::class)]
#[UsesClass(ApprovalFloors::class)]
#[UsesClass(FloorHit::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(ChangedPaths::class)]
#[UsesClass(ChangedPath::class)]
#[UsesClass(ChangeNotRead::class)]
#[UsesClass(ProtectedChanges::class)]
#[UsesClass(ProtectedPaths::class)]
#[UsesClass(ProtectedPathRefused::class)]
#[UsesClass(CommitNameRefused::class)]
#[UsesClass(Mirrors::class)]
#[UsesClass(ProjectNameRefused::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
final class ProtectedHeadsOfMirrorsTest extends TestCase
{
    private string $mirrors;

    private TemporaryRepository $repository;

    public function testAHeadIsCheckedAgainstTheListOfItsOwnProject(): void
    {
        $head = $this->repository->commitFile('bin/check', 'two');

        $changes = $this->heads(['alpha' => ['bin/check'], 'beta' => []])->of('alpha', $head);

        self::assertSame(['bin/check'], [...$changes->paths]);
    }

    public function testAHeadNamesEveryFloorOfEachPathThatIsOnOne(): void
    {
        $this->repository->commitFile('bin/check', 'two');
        $head = $this->repository->commitFile('gates/rule', 'one');

        $changes = $this->heads(['alpha' => ['bin/check', 'gates']], ['alpha' => ['permissions' => ['gates/rule'], 'approval_system' => ['gates']]])->of('alpha', $head);

        self::assertSame(['bin/check', 'gates/rule'], [...$changes->paths]);
        self::assertEquals([new FloorHit('gates/rule', [ApprovalFloor::ApprovalSystem, ApprovalFloor::Permissions])], $changes->floors);
    }

    public function testAHeadOfAProjectWithoutAListTouchesNoProtectedPath(): void
    {
        $head = $this->repository->commitFile('bin/check', 'two');

        self::assertFalse($this->heads(['beta' => ['bin/check']])->of('alpha', $head)->touchesProtectedPaths());
    }

    public function testAHeadThatIsNoFullCommitNameCountsAsProtected(): void
    {
        $changes = $this->heads([])->of('alpha', 'feat/side');

        self::assertTrue($changes->touchesProtectedPaths());
        self::assertStringContainsString('"feat/side" is not a full commit name', (string) $changes->unreadable);
    }

    public function testAProjectNameThatIsNoFolderNameCountsAsProtected(): void
    {
        $changes = $this->heads([])->of('../alpha', $this->repository->objectAt('HEAD'));

        self::assertTrue($changes->touchesProtectedPaths());
        self::assertStringContainsString('is not a project name that can be a folder name', (string) $changes->unreadable);
    }

    public function testAProtectedPathThatIsNoPathOfTheRepositoryCountsAsProtected(): void
    {
        $changes = $this->heads(['alpha' => ['../outside']])->of('alpha', $this->repository->objectAt('HEAD'));

        self::assertTrue($changes->touchesProtectedPaths());
        self::assertStringContainsString('"../outside" is not a protected path', (string) $changes->unreadable);
    }

    // The mirror's own main stays at the first commit, because a landing fetches main without writing a ref.
    public function testAHeadThatHoldsAMainNewerThanTheMirrorsIsCheckedAgainstTheMainOfItsLanding(): void
    {
        $this->repository->checkoutNewBranch('newer-main');
        $main = $this->repository->commitFile('bin/check', 'changed on main by somebody else');
        $head = $this->repository->commitFile('src/widget.txt', 'one');
        $heads = $this->heads(['alpha' => ['bin/check']]);

        self::assertSame([], [...$heads->ofLanding($this->landing($head, $main))->paths]);
        self::assertSame(['bin/check'], [...$heads->of('alpha', $head)->paths]);
    }

    public function testAProtectedChangeOfTheHeadsOwnIsListedOnAMirrorBehindMain(): void
    {
        $this->repository->checkoutNewBranch('newer-main');
        $main = $this->repository->commitFile('src/widget.txt', 'one');
        $head = $this->repository->commitFile('bin/check', 'two');

        self::assertSame(['bin/check'], [...$this->heads(['alpha' => ['bin/check']])->ofLanding($this->landing($head, $main))->paths]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mainsThatCannotBeRead(): iterable
    {
        yield 'a commit the mirror lacks' => [str_repeat('a', 40), 'is not a commit of the repository'];
        yield 'a branch name' => ['main', '"main" is not a full commit name'];
        yield 'an option' => ['--all', '"--all" is not a full commit name'];
    }

    #[DataProvider('mainsThatCannotBeRead')]
    public function testALandingWhoseMainCannotBeReadCountsAsProtected(string $main, string $reason): void
    {
        $changes = $this->heads([])->ofLanding($this->landing($this->repository->objectAt('HEAD'), $main));

        self::assertTrue($changes->touchesProtectedPaths());
        self::assertStringContainsString($reason, (string) $changes->unreadable);
    }

    public function testALandingWhoseHeadIsNoFullCommitNameCountsAsProtected(): void
    {
        self::assertTrue($this->heads([])->ofLanding($this->landing('feat/side', $this->repository->objectAt('HEAD')))->touchesProtectedPaths());
    }

    public function testTheCheckedAnswerStillThrowsARefusalForTheCommand(): void
    {
        $this->expectException(CommitNameRefused::class);

        $_ = $this->heads([])->checked('alpha', 'feat/side');
    }

    protected function setUp(): void
    {
        $this->mirrors = sys_get_temp_dir().'/intakt-mirrors-'.bin2hex(random_bytes(6));
        mkdir($this->mirrors);
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('bin/check', 'one');
        $this->repository->checkoutNewBranch('feat/side');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->mirrors);
        $this->repository->remove();
    }

    private function landing(string $head, string $main): BranchMerge
    {
        return new BranchMerge('alpha', 'feat/side', $head, 'main', $main);
    }

    /**
     * @param array<string, list<string>>                $protectedPaths
     * @param array<string, array<string, list<string>>> $floors
     */
    private function heads(array $protectedPaths, array $floors = []): ProtectedHeadsOfMirrors
    {
        $this->repository->checkout('main');
        symlink($this->repository->path.'/.git', $this->mirrors.'/alpha.git');

        return new ProtectedHeadsOfMirrors(new ListProtectedChanges(new ChangedPaths(new HardenedGit())), new Mirrors($this->mirrors), $protectedPaths, $floors);
    }
}
