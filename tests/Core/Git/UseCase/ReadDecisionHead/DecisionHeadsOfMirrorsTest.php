<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\ReadDecisionHead;

use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\HeadDecisionContent;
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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DecisionHeadsOfMirrors::class)]
#[CoversClass(HeadDecisionContent::class)]
final class DecisionHeadsOfMirrorsTest extends TestCase
{
    private string $mirrors;

    private TemporaryRepository $repository;

    private string $main;

    private DependencyDecision $decision;

    /** @var list<?string> */
    private array $comparedLocks = [];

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

        return new DecisionHeadsOfMirrors(new ListProtectedChanges($changed), new DecideDependencyChange($changed, new RevisionFiles(new HardenedGit()), $language), new Mirrors($this->mirrors), ['alpha' => ['bin/check']])->of($project, $head, $newestMain);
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
