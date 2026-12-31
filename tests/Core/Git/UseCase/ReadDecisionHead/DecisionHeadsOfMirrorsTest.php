<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\ReadDecisionHead;

use Closure;
use Intakt\Core\Git\Contract\ApprovalFloor;
use Intakt\Core\Git\Contract\FloorDecision;
use Intakt\Core\Git\Contract\FloorHit;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\HeadDecisionContent;
use Intakt\Core\Git\Domain\ApprovalFloors;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\DecideDependencyChange\DecideDependencyChange;
use Intakt\Core\Git\UseCase\DecideDependencyChange\RevisionFiles;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ListProtectedChanges;
use Intakt\Core\Git\UseCase\ReadDecisionHead\DecisionHeadsOfMirrors;
use Intakt\Plugin\Language\Contract\DependencyDecision;
use Intakt\Plugin\Language\Contract\DependencyFiles;
use Intakt\Plugin\Language\Contract\DependencyFinding;
use Intakt\Plugin\Language\Contract\DependencyPath;
use Intakt\Plugin\Language\Contract\Language;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DecisionHeadsOfMirrors::class)]
#[CoversClass(HeadDecisionContent::class)]
#[CoversClass(ListProtectedChanges::class)]
#[CoversClass(ApprovalFloors::class)]
#[CoversClass(FloorDecision::class)]
#[CoversClass(FloorHit::class)]
final class DecisionHeadsOfMirrorsTest extends TestCase
{
    private string $mirrors;

    private TemporaryRepository $repository;

    private string $main;

    private DependencyDecision $decision;

    /** @var list<?string> */
    private array $comparedLocks = [];

    /** @var array<string, list<string>> */
    private array $floors = ['approval_system' => ['gates'], 'permissions' => ['run']];

    public function testAHeadShowsItsProtectedDiffAndItsDependencyDecision(): void
    {
        $head = $this->repository->commitFile('bin/check', 'two');
        $this->decision = DependencyDecision::of([new DependencyFinding('acme/tool', 'is not from a trusted vendor')], [], 'the change');

        $content = $this->read('alpha', $head, $this->main);

        self::assertSame(['bin/check'], [...$content?->protected->paths ?? []]);
        self::assertSame($this->decision->findings, $content?->dependencies->findings);
    }

    // Unread and not empty, because a caller must tell a head that shows nothing from one nobody could read.
    public function testAHeadThatChangesNothingTheOwnerDecidesIsReadAsShowingNothing(): void
    {
        $head = $this->repository->commitFile('src/widget.txt', 'one');

        $content = $this->read('alpha', $head, $this->main);

        self::assertInstanceOf(HeadDecisionContent::class, $content);
        self::assertSame([true, false], [$content->protected->paths->isEmpty(), $content->dependencies->needsOwner()]);
    }

    // The branch holds a main the mirror lacks, as after landing's own merge, and main's protected change would count as the head's.
    public function testAHeadThatHoldsANewerMainThanTheMirrorStaysUnreadUntilTheMirrorCaughtUp(): void
    {
        $this->repository->checkoutNewBranch('newer-main');
        $newerMain = $this->repository->commitFile('bin/check', 'changed on main by somebody else');
        $head = $this->repository->commitFile('src/widget.txt', 'one');

        $behind = $this->read('alpha', $head, $newerMain);
        $this->repository->merge('newer-main~1');
        $caughtUp = $this->read('alpha', $head, $newerMain);

        self::assertNotInstanceOf(HeadDecisionContent::class, $behind);
        self::assertSame([], [...$caughtUp?->protected->paths ?? ['unread']]);
    }

    // Moved right after the check that main is new enough, because a mirror update can run beside this read.
    public function testAMainThatMovesDuringTheReadDoesNotChangeWhatTheHeadIsComparedWith(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('bin/check', 'changed on main by somebody else');
        $newerMain = $this->repository->commitFile('composer.lock', 'of the newer main');
        $this->repository->checkoutNewBranch('feat/on-newer-main');
        $head = $this->repository->commitFile('src/widget.txt', 'one');

        $content = $this->whileMainGoesBackTo($this->main, fn (): ?HeadDecisionContent => $this->read('alpha', $head, $newerMain));

        self::assertSame($this->main, $this->repository->objectAt('refs/heads/main'));
        self::assertSame([], [...$content?->protected->paths ?? ['unread']]);
        self::assertSame(['of the newer main'], $this->comparedLocks);
    }

    public function testAHeadWhoseDependencyChangeCouldNotBeReadStaysUnread(): void
    {
        $head = $this->repository->commitFile('bin/check', 'two');
        $this->decision = DependencyDecision::unreadable('acme/tool', 'the upstream tag could not be read');

        self::assertNotInstanceOf(HeadDecisionContent::class, $this->read('alpha', $head, $this->main));
    }

    public function testAHeadTheMirrorLacksAndAProjectNameThatIsNoFolderNameStayUnread(): void
    {
        self::assertNotInstanceOf(HeadDecisionContent::class, $this->read('alpha', str_repeat('a', 40), $this->main));
        self::assertNotInstanceOf(HeadDecisionContent::class, $this->read('../alpha', $this->main, $this->main));
    }

    public function testAHeadShowsItsFloorPathsApartFromItsOtherProtectedPaths(): void
    {
        $this->repository->commitFile('gates/rule', 'one');
        $this->repository->commitFile('run/job', 'one');
        $head = $this->repository->commitFile('bin/check', 'two');

        $protected = $this->read('alpha', $head, $this->main)?->protected;

        self::assertSame(['bin/check'], [...$protected->paths ?? []]);
        self::assertEquals([new FloorHit('gates/rule', [ApprovalFloor::ApprovalSystem]), new FloorHit('run/job', [ApprovalFloor::Permissions])], $protected?->floor?->hits);
    }

    public function testAProjectWithoutFloorsShowsNoFloorDecision(): void
    {
        $this->floors = [];
        $head = $this->repository->commitFile('gates/rule', 'one');

        $protected = $this->read('alpha', $head, $this->main)?->protected;

        self::assertSame([['gates/rule'], null], [[...$protected->paths ?? []], $protected?->floor]);
    }

    /**
     * @return iterable<string, array{Closure(TemporaryRepository): void}>
     */
    public static function reworksThatKeepTheFloor(): iterable
    {
        yield 'an unrelated file' => [static function (TemporaryRepository $work): void {
            $work->commitFile('src/widget.txt', 'one');
        }];
        yield 'an unrelated protected file' => [static function (TemporaryRepository $work): void {
            $work->commitFile('bin/check', 'two');
        }];
        yield 'a floor file changed and put back' => [static function (TemporaryRepository $work): void {
            $work->commitFile('gates/rule', 'two');
            $work->commitFile('gates/rule', 'approved');
        }];
    }

    /**
     * @param Closure(TemporaryRepository): void $rework
     */
    #[DataProvider('reworksThatKeepTheFloor')]
    public function testAReworkThatKeepsEveryFloorEntryShowsTheSameFloorDecision(Closure $rework): void
    {
        $this->repository->commitFile('gates/rule', 'approved');
        $approved = $this->floorOfTheBranch();

        $rework($this->repository);

        self::assertSame($approved, $this->floorOfTheBranch());
    }

    /**
     * @return iterable<string, array{Closure(TemporaryRepository): void, Closure(TemporaryRepository): void}>
     */
    public static function reworksThatChangeAFloorEntryOrPath(): iterable
    {
        $file = static function (TemporaryRepository $work): void {
            $work->commitFile('gates/rule', 'approved');
        };
        // Committed with a file beside it, because the helper that commits stages whatever else changed in the work tree.
        $then = static fn (Closure $change): Closure => static function (TemporaryRepository $work) use ($change): void {
            $change($work->path);
            $work->commitFile('src/marker.txt', bin2hex(random_bytes(4)));
        };
        $linkTo = static fn (string $target): Closure => $then(static function (string $path) use ($target): void {
            new Filesystem()->remove($path.'/gates/rule');
            new Filesystem()->mkdir($path.'/gates');
            symlink($target, $path.'/gates/rule');
        });
        $submoduleAt = static fn (string $digit): Closure => static function (TemporaryRepository $work) use ($digit): void {
            $work->commitSubmodule('gates/rule', str_repeat($digit, 40));
        };

        yield 'other bytes' => [$file, $then(static fn (string $path) => file_put_contents($path.'/gates/rule', 'changed'))];
        yield 'the executable bit' => [$file, $then(static fn (string $path) => chmod($path.'/gates/rule', 0o755))];
        yield 'a symlink in place of the file' => [$file, $linkTo('approved')];
        yield 'another symlink target' => [$linkTo('one'), $linkTo('two')];
        yield 'another commit of a submodule' => [$submoduleAt('1'), $submoduleAt('2')];
        yield 'the file deleted' => [$file, $then(static fn (string $path) => unlink($path.'/gates/rule'))];
        yield 'the file renamed on the floor' => [$file, $then(static fn (string $path) => rename($path.'/gates/rule', $path.'/gates/other'))];
        yield 'the file renamed off the floor' => [$file, $then(static fn (string $path) => rename($path.'/gates/rule', $path.'/src.rule'))];
        yield 'another path of the same floor' => [$file, $then(static fn (string $path) => file_put_contents($path.'/gates/more', 'new'))];
        yield 'a path of the other floor' => [$file, $then(static function (string $path): void {
            new Filesystem()->dumpFile($path.'/run/job', 'new');
        })];
    }

    /**
     * @param Closure(TemporaryRepository): void $approve
     * @param Closure(TemporaryRepository): void $rework
     */
    #[DataProvider('reworksThatChangeAFloorEntryOrPath')]
    public function testAReworkThatChangesAFloorEntryOrPathShowsAnotherFloorDecision(Closure $approve, Closure $rework): void
    {
        $approve($this->repository);
        $approved = $this->floorOfTheBranch();

        $rework($this->repository);

        self::assertNotSame($approved, $this->floorOfTheBranch());
    }

    public function testAPathMovedToAnotherFloorShowsAnotherFloorDecisionOverTheSameFiles(): void
    {
        $this->repository->commitFile('gates/rule', 'approved');
        $approved = $this->floorOfTheBranch();

        $this->floors = ['permissions' => ['gates']];

        self::assertNotSame($approved, $this->floorOfTheBranch());
    }

    public function testAPathAddedToASecondFloorShowsAnotherFloorDecisionOverTheSameFiles(): void
    {
        $this->repository->commitFile('gates/rule', 'approved');
        $approved = $this->floorOfTheBranch();

        $this->floors['permissions'][] = 'gates/rule';

        self::assertNotSame($approved, $this->floorOfTheBranch());
    }

    public function testReorderedFloorListsShowTheSameFloorDecision(): void
    {
        $this->repository->commitFile('run/job', 'one');
        $this->repository->commitFile('gates/rule', 'approved');
        $approved = $this->floorOfTheBranch();

        $this->floors = ['permissions' => ['other', 'run'], 'approval_system' => ['nothing', 'gates']];

        self::assertSame($approved, $this->floorOfTheBranch());
    }

    public function testAChangedProtectedPathOffTheFloorsMovesOnlyTheOtherDecision(): void
    {
        $this->repository->commitFile('gates/rule', 'approved');
        $first = $this->read('alpha', $this->repository->commitFile('bin/check', 'two'), $this->main)?->protected;
        $this->repository->checkout('feat/side');
        $second = $this->read('alpha', $this->repository->commitFile('bin/check', 'three'), $this->main)?->protected;

        self::assertSame($first?->floor?->identity, $second?->floor?->identity);
        self::assertNotSame($first?->digest, $second?->digest);
    }

    public function testAHeadWhoseTreeCannotBeReadStaysUnread(): void
    {
        $head = $this->repository->commitFile('gates/rule', 'one');

        $content = $this->whileGitRefuses('ls-tree', fn (): ?HeadDecisionContent => $this->read('alpha', $head, $this->main));

        self::assertNotInstanceOf(HeadDecisionContent::class, $content);
    }

    protected function setUp(): void
    {
        $this->decision = DependencyDecision::of([], [], 'nothing changed');
        $this->mirrors = sys_get_temp_dir().'/intakt-mirrors-'.bin2hex(random_bytes(6));
        mkdir($this->mirrors);
        $this->repository = new TemporaryRepository();
        $this->main = $this->repository->commitFile('bin/check', 'one');
        symlink($this->repository->path.'/.git', $this->mirrors.'/alpha.git');
        $this->repository->checkoutNewBranch('feat/side');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->mirrors);
        $this->repository->remove();
    }

    private function read(string $project, string $head, string $newestMain): ?HeadDecisionContent
    {
        $this->repository->checkout('main');
        $language = self::createStub(Language::class);
        $language->method('dependencyFiles')->willReturn([new DependencyPath('composer.lock')]);
        $language->method('decideDependencies')->willReturnCallback(function (iterable $bases): DependencyDecision {
            foreach ($bases as $files) {
                self::assertInstanceOf(DependencyFiles::class, $files);
                $this->comparedLocks[] = $files->of('composer.lock');
            }

            return $this->decision;
        });
        $changed = new ChangedPaths(new HardenedGit());

        return new DecisionHeadsOfMirrors(new ListProtectedChanges($changed), new DecideDependencyChange($changed, new RevisionFiles(new HardenedGit()), $language), new Mirrors($this->mirrors), ['alpha' => ['bin/check', 'gates', 'run']], ['alpha' => $this->floors])->of($project, $head, $newestMain);
    }

    // Back on the branch afterwards, because a read leaves the work tree on main and a rework commits to the branch.
    private function floorOfTheBranch(): string
    {
        $content = $this->read('alpha', $this->repository->objectAt('refs/heads/feat/side'), $this->main);
        $this->repository->checkout('feat/side');

        return $content?->protected->floor->identity ?? self::fail('The head hits a floor.');
    }

    /**
     * @param callable(): ?HeadDecisionContent $read
     */
    private function whileGitRefuses(string $command, callable $read): ?HeadDecisionContent
    {
        $path = (string) getenv('PATH');
        $shim = $this->mirrors.'/bin';
        mkdir($shim);
        file_put_contents($shim.'/git', implode("\n", [
            '#!/bin/sh',
            'PATH='.escapeshellarg($path),
            'export PATH',
            'case " $* " in *" '.$command.' "*) exit 1;; esac',
            'exec git "$@"',
            '',
        ]));
        chmod($shim.'/git', 0o755);
        putenv('PATH='.$shim.':'.$path);

        try {
            return $read();
        } finally {
            putenv('PATH='.$path);
        }
    }

    /**
     * @param callable(): ?HeadDecisionContent $read
     */
    private function whileMainGoesBackTo(string $commit, callable $read): ?HeadDecisionContent
    {
        // A git on PATH that moves main once it has answered whether main holds a commit, so the order is forced and not hoped for.
        $path = (string) getenv('PATH');
        $shim = $this->mirrors.'/bin';
        mkdir($shim);
        file_put_contents($shim.'/git', implode("\n", [
            '#!/bin/sh',
            'PATH='.escapeshellarg($path),
            'export PATH',
            'case " $* " in *" --is-ancestor "*) git "$@"; answer=$?; git --git-dir='.escapeshellarg($this->repository->path.'/.git').' update-ref refs/heads/main '.$commit.'; exit $answer;; esac',
            'exec git "$@"',
            '',
        ]));
        chmod($shim.'/git', 0o755);
        putenv('PATH='.$shim.':'.$path);

        try {
            return $read();
        } finally {
            putenv('PATH='.$path);
        }
    }
}
