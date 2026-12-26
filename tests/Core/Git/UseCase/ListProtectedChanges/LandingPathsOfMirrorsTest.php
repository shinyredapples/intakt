<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\ListProtectedChanges;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\LandingPathsNotRead;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Domain\ChangedPath;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\ProjectNameRefused;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\CommitNameRefused;
use Intakt\Core\Git\UseCase\ListProtectedChanges\LandingPathsOfMirrors;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(LandingPathsOfMirrors::class)]
#[CoversClass(LandingPathsNotRead::class)]
#[CoversClass(ChangedPaths::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(ChangedPath::class)]
#[UsesClass(ChangeNotRead::class)]
#[UsesClass(CommitNameRefused::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(Mirrors::class)]
#[UsesClass(Paths::class)]
#[UsesClass(ProjectNameRefused::class)]
final class LandingPathsOfMirrorsTest extends TestCase
{
    private string $mirrors;

    private TemporaryRepository $repository;

    private string $main;

    // Main moves on after the landing and changed something before it, because neither belongs to the change that landed.
    public function testOnlyThePathsBetweenTheMainOfTheLandingAndItsHeadAreListed(): void
    {
        $this->repository->commitFile('src/new.txt', 'one');
        $head = $this->repository->removeFile('old.txt');
        $this->repository->commitFile('src/later.txt', 'by the next landing');

        $paths = [...$this->paths()->of($this->landing('alpha', $head, $this->main))];

        self::assertSame(['old.txt', 'src/new.txt'], $paths);
    }

    /**
     * @return iterable<string, array{string, ?string, ?string, string}>
     */
    public static function landingsThatCannotBeRead(): iterable
    {
        yield 'a head the mirror lacks' => ['alpha', str_repeat('a', 40), null, 'git diff-tree failed'];
        yield 'a main the mirror lacks' => ['alpha', null, str_repeat('a', 40), 'git diff-tree failed'];
        yield 'an option as the head' => ['alpha', '--stdin', null, 'is not a full commit name'];
        yield 'a branch as the main' => ['alpha', null, 'main', 'is not a full commit name'];
        yield 'a project without a mirror' => ['beta', null, null, 'is no folder'];
        yield 'a project name that leaves the mirrors' => ['../alpha', null, null, 'is not a project name that can be a folder name'];
    }

    #[DataProvider('landingsThatCannotBeRead')]
    public function testALandingThatCannotBeReadIsAFailureAndNeverAnEmptyList(string $project, ?string $head, ?string $main, string $reason): void
    {
        $this->expectException(LandingPathsNotRead::class);
        $this->expectExceptionMessage($reason);

        $_ = $this->paths()->of($this->landing($project, $head ?? $this->main, $main ?? $this->main));
    }

    protected function setUp(): void
    {
        $this->mirrors = sys_get_temp_dir().'/intakt-mirrors-'.bin2hex(random_bytes(6));
        mkdir($this->mirrors);
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('old.txt', 'one');
        $this->main = $this->repository->commitFile('before.txt', 'by the landing before');
        symlink($this->repository->path.'/.git', $this->mirrors.'/alpha.git');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->mirrors);
        $this->repository->remove();
    }

    private function landing(string $project, string $head, string $main): BranchMerge
    {
        return new BranchMerge($project, 'feat/side', $head, 'main', $main);
    }

    private function paths(): LandingPathsOfMirrors
    {
        return new LandingPathsOfMirrors(new ChangedPaths(new HardenedGit()), new Mirrors($this->mirrors));
    }
}
