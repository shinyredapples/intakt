<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\ListProtectedChanges;

use Closure;
use Intakt\Core\Git\Contract\FloorHit;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Contract\RevisedCommit;
use Intakt\Core\Git\Domain\ApprovalFloors;
use Intakt\Core\Git\Domain\ChangedPath;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\Domain\ProtectedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\UnchangedFloorPathsOfRepository;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(UnchangedFloorPathsOfRepository::class)]
#[UsesClass(ChangedPaths::class)]
#[UsesClass(ChangedPath::class)]
#[UsesClass(ChangeNotRead::class)]
#[UsesClass(ApprovalFloors::class)]
#[UsesClass(ProtectedPaths::class)]
#[UsesClass(FloorHit::class)]
#[UsesClass(Paths::class)]
#[UsesClass(RevisedCommit::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(RepositoryAttributesRefused::class)]
final class UnchangedFloorPathsOfRepositoryTest extends TestCase
{
    private const array FLOORS = ['widget' => ['approval_system' => ['gates'], 'permissions' => ['.github']]];

    private TemporaryRepository $repository;

    private string $answered;

    public function testAFloorFileWithTheSameBytesAndModeIsNamedAndAChangedOneIsNot(): void
    {
        $revised = $this->repository->commitFile('gates/rule', "changed\n");

        self::assertSame(['.github/ci.yml'], $this->named($revised));
    }

    public function testAFileOnNoFloorIsNeverNamed(): void
    {
        $revised = $this->repository->commitFile('src/thing.php', "reworked\n");

        self::assertSame(['.github/ci.yml', 'gates/rule'], $this->named($revised));
    }

    /**
     * @return iterable<string, array{Closure(TemporaryRepository): string}>
     */
    public static function changesOfTheRule(): iterable
    {
        yield 'other bytes' => [static fn (TemporaryRepository $repository): string => $repository->commitFile('gates/rule', "two\n")];
        yield 'the executable bit' => [static fn (TemporaryRepository $repository): string => $repository->makeExecutable('gates/rule')];
        yield 'deleted' => [static fn (TemporaryRepository $repository): string => $repository->removeFile('gates/rule')];
        yield 'renamed' => [static function (TemporaryRepository $repository): string {
            rename($repository->path.'/gates/rule', $repository->path.'/gates/other');

            // Another file, because its commit stages the rename with it.
            return $repository->commitFile('src/thing.php', "renamed\n");
        }];
    }

    /**
     * @param Closure(TemporaryRepository): string $change
     */
    #[DataProvider('changesOfTheRule')]
    public function testAFloorFileThatIsNotAsItWasIsNotNamed(Closure $change): void
    {
        $change($this->repository);

        self::assertSame(['.github/ci.yml'], $this->named($this->repository->objectAt('HEAD')));
    }

    // Absent from both commits, so there is no file entry that could be the same.
    public function testAFileDeletedBeforeTheAnswerIsNotNamed(): void
    {
        $this->answered = $this->repository->removeFile('gates/old');

        self::assertSame(['.github/ci.yml', 'gates/rule'], $this->named($this->repository->commitFile('src/thing.php', "reworked\n")));
    }

    public function testAChangeThatHitsNoFloorNamesNothing(): void
    {
        self::assertSame([], $this->named($this->answered, new RevisedCommit('gadget', $this->directory(), $this->answered)));
    }

    public function testAnAnsweredCommitTheRepositoryDoesNotHoldNamesNothing(): void
    {
        self::assertSame([], $this->named(str_repeat('a', 40)));
    }

    public function testAnAnsweredNameThatIsNoCommitNamesNothing(): void
    {
        $revised = $this->answered;
        $this->answered = $this->repository->objectAt($revised.'^{tree}');

        self::assertSame([], $this->named($revised));
    }

    public function testAnAnsweredNameThatIsNotAFullCommitIdNamesNothing(): void
    {
        $revised = $this->answered;
        $this->answered = 'main';

        self::assertSame([], $this->named($revised));
    }

    public function testAShallowHistoryNamesNothing(): void
    {
        $this->repository->cutHistoryBelow($this->answered);

        self::assertSame([], $this->named($this->answered));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('gates/old', "old\n");
        $this->repository->checkoutNewBranch('head');
        $this->repository->commitFile('gates/rule', "one\n");
        $this->answered = $this->repository->commitFile('.github/ci.yml', "on: push\n");
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    private function directory(): string
    {
        return $this->repository->path.'/.git';
    }

    /**
     * @return list<string>
     */
    private function named(string $commit, ?RevisedCommit $revised = null): array
    {
        $paths = new UnchangedFloorPathsOfRepository(new ChangedPaths(new HardenedGit()), self::FLOORS);
        // Main checked out, because the repository's HEAD names main.
        $this->repository->checkout('main');
        $named = [...$paths->of($revised ?? new RevisedCommit('widget', $this->directory(), $commit), $this->answered)];
        $this->repository->checkout('head');

        return $named;
    }
}
