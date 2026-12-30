<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\DecideDependencyChange;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\Domain\ComparedHead;
use Intakt\Core\Git\UseCase\DecideDependencyChange\DecideDependencyChange;
use Intakt\Core\Git\UseCase\DecideDependencyChange\DependencyFileNotRegular;
use Intakt\Core\Git\UseCase\DecideDependencyChange\RevisionFiles;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\CommitNameRefused;
use Intakt\Plugin\Language\Contract\DependencyDecision;
use Intakt\Plugin\Language\Contract\DependencyFile;
use Intakt\Plugin\Language\Contract\DependencyFiles;
use Intakt\Plugin\Language\Contract\DependencyFinding;
use Intakt\Plugin\Language\Contract\Language;
use Intakt\Plugin\Language\Contract\NewPackage;
use Intakt\Plugin\PhpLanguage\Domain\ComposerPolicy;
use Intakt\Plugin\PhpLanguage\Domain\ComposerState;
use Intakt\Plugin\PhpLanguage\Domain\GitHubCommit;
use Intakt\Plugin\PhpLanguage\Domain\LockedPackage;
use Intakt\Plugin\PhpLanguage\Domain\LockedPackageChanges;
use Intakt\Plugin\PhpLanguage\Domain\PackageName;
use Intakt\Plugin\PhpLanguage\Domain\RequirementChanges;
use Intakt\Plugin\PhpLanguage\Domain\SettingChanges;
use Intakt\Plugin\PhpLanguage\Domain\TrustedPackages;
use Intakt\Plugin\PhpLanguage\Infrastructure\PhpLanguage;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Plugin\PhpLanguage\ComposerFiles;
use Intakt\Tests\Plugin\PhpLanguage\LockedCommits;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(DecideDependencyChange::class)]
#[CoversClass(RevisionFiles::class)]
#[CoversClass(DependencyFileNotRegular::class)]
#[UsesClass(ChangedPaths::class)]
#[UsesClass(ChangeNotRead::class)]
#[UsesClass(ComparedHead::class)]
#[UsesClass(CommitNameRefused::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(PhpLanguage::class)]
#[UsesClass(ComposerPolicy::class)]
#[UsesClass(ComposerState::class)]
#[UsesClass(GitHubCommit::class)]
#[UsesClass(LockedPackage::class)]
#[UsesClass(LockedPackageChanges::class)]
#[UsesClass(PackageName::class)]
#[UsesClass(RequirementChanges::class)]
#[UsesClass(SettingChanges::class)]
#[UsesClass(TrustedPackages::class)]
#[UsesClass(DependencyDecision::class)]
#[UsesClass(DependencyFile::class)]
#[UsesClass(DependencyFiles::class)]
#[UsesClass(DependencyFinding::class)]
#[UsesClass(NewPackage::class)]
final class DecideDependencyChangeTest extends TestCase
{
    private TemporaryRepository $repository;

    public function testABranchBehindMainIsAskedOnlyAboutThePackageItAdds(): void
    {
        $this->repository->checkoutNewBranch('feat/tool');
        $this->repository->checkout('main');
        $this->commit(ComposerFiles::sample()->requiring('symfony/uid', '^8.0')->locking(ComposerFiles::entry('symfony/uid', 'v8.0.0', LockedCommits::UID_8_0_0)));
        $this->repository->checkout('feat/tool');
        $head = $this->commit(ComposerFiles::sample()->requiring('acme/tool', '^1.0')->locking(ComposerFiles::entry('acme/tool', '1.0.0', LockedCommits::OTHER)));

        $decision = $this->decide($head);

        self::assertEquals([new DependencyFinding('acme/tool', 'is not from a trusted vendor')], $decision->findings);
        self::assertSame(['acme/tool'], $this->packagesOf($decision));
    }

    public function testABranchBehindMainThatAddsATrustedPackageIsRoutine(): void
    {
        $this->repository->checkoutNewBranch('feat/uid');
        $this->repository->checkout('main');
        $this->commit(ComposerFiles::sample()->requiring('acme/tool', '^1.0')->locking(ComposerFiles::entry('acme/tool', '1.0.0', LockedCommits::OTHER)));
        $this->repository->checkout('feat/uid');
        $head = $this->commit(ComposerFiles::sample()->requiring('symfony/uid', '^8.0')->locking(ComposerFiles::entry('symfony/uid', 'v8.0.0', LockedCommits::UID_8_0_0)));

        $decision = $this->decide($head);

        self::assertFalse($decision->needsOwner());
        self::assertSame(['symfony/uid'], $this->packagesOf($decision));
    }

    public function testAHeadWithoutHistoryInCommonWithMainHasEveryPackageNew(): void
    {
        $this->repository->checkoutOrphan('feat/orphan');
        // A file of its own first, because a root commit equal to main's in tree, message and second would be main's own commit.
        $this->repository->commitFile('README.md', 'orphan');
        $head = $this->commit(ComposerFiles::sample());

        self::assertSame(['php', 'symfony/console'], $this->packagesOf($this->decide($head)));
    }

    public function testALockFileThatIsASymbolicLinkNeedsTheOwner(): void
    {
        $this->repository->checkoutNewBranch('feat/link');
        unlink($this->repository->path.'/composer.lock');
        symlink('/etc/hostname', $this->repository->path.'/composer.lock');
        $head = $this->repository->commitFile('README.md', 'linked');

        $decision = $this->decide($head);

        self::assertTrue($decision->needsOwner());
        self::assertSame('the change', $decision->findings[0]->subject);
        self::assertSame('the change could not be read: composer.lock at '.$head.' is not a regular file', $decision->findings[0]->reason);
    }

    // The link leads to a file of the same repository, so what Composer installs changes while the link's own object stays the same.
    public function testALockFileThatIsASymbolicLinkIsADecisionAboutThisHeadOnly(): void
    {
        $this->repository->checkoutNewBranch('feat/link');
        $this->repository->commitFile('real.lock', 'one');
        $linked = $this->linkLockFileTo('real.lock');
        $behindTheLink = $this->repository->commitFile('real.lock', 'two');

        $identity = $this->decide($linked)->identity;

        self::assertNotNull($identity);
        self::assertSame($identity, $this->decide($linked)->identity);
        self::assertNotContains($this->decide($behindTheLink)->identity, [$identity, null]);
    }

    public function testALinkTheHeadReplacesIsADecisionToo(): void
    {
        $this->linkLockFileTo('/etc/hostname');
        $this->repository->checkoutNewBranch('feat/file');
        unlink($this->repository->path.'/composer.lock');

        $decision = $this->decide($this->commit(ComposerFiles::sample()));

        self::assertTrue($decision->needsOwner());
        self::assertNotNull($decision->identity);
    }

    public function testAHeadTheRepositoryLacksIsNoDecision(): void
    {
        self::assertNull($this->decide(str_repeat('a', 40))->identity);
    }

    public function testAHeadThatIsNoCommitOfTheRepositoryNeedsTheOwner(): void
    {
        self::assertTrue($this->decide(str_repeat('a', 40))->needsOwner());
    }

    // Through a folder that is gone, because Symfony Process throws the same RuntimeException family for it as for a timeout, which a test cannot wait for.
    public function testAGitCallThatCannotRunIsAChangeThatCannotBeRead(): void
    {
        try {
            new RevisionFiles(new HardenedGit())->at($this->repository->path.'/gone', str_repeat('a', 40), ['composer.lock']);
            self::fail('A git call that cannot run must not read as files.');
        } catch (ChangeNotRead $unread) {
            self::assertStringContainsString('git ls-tree did not run: ', $unread->getMessage());
        }
    }

    public function testAHeadThatIsNoFullCommitNameIsRefused(): void
    {
        $this->expectException(CommitNameRefused::class);

        $this->decide('main');
    }

    public function testAShaOneLongPrefixOfAShaTwoFiftySixHeadIsRefused(): void
    {
        $this->repository->remove();
        $this->repository = new TemporaryRepository('sha256');
        $head = $this->commit(ComposerFiles::sample());

        $this->expectException(CommitNameRefused::class);

        $this->decide(substr($head, 0, 40));
    }

    public function testAFullShaTwoFiftySixHeadIsDecided(): void
    {
        $this->repository->remove();
        $this->repository = new TemporaryRepository('sha256');
        $head = $this->commit(ComposerFiles::sample());

        self::assertFalse($this->decide($head)->needsOwner());
    }

    /**
     * @return iterable<string, array{?string, int, int}>
     */
    public static function firstComparisons(): iterable
    {
        yield 'read in time' => ['read', 0, 2];
        yield 'read too slowly' => [null, 60, 1];
    }

    // On a criss-cross history, because only that has more than one merge base to compare with.
    #[DataProvider('firstComparisons')]
    public function testTheComparisonsWithMainEndAtTheirTimeLimit(?string $identity, int $seconds, int $comparisons): void
    {
        $this->repository->checkoutNewBranch('feat/side');
        $this->repository->commitFile('src/a.php', 'side');
        $this->repository->checkout('main');
        $this->repository->commitFile('src/b.php', 'main');
        $this->repository->checkoutNewBranch('feat/earlier-main');
        $this->repository->checkout('main');
        $this->repository->merge('feat/side');
        $this->repository->checkout('feat/side');
        $head = $this->repository->merge('feat/earlier-main');
        $this->repository->checkout('main');
        $clock = new MockClock();
        $made = 0;
        $language = self::createStub(Language::class);
        $language->method('decideDependencies')->willReturnCallback(static function (iterable $bases) use ($clock, $seconds, &$made): DependencyDecision {
            foreach ($bases as $_) {
                ++$made;
                $clock->sleep($seconds);
            }

            return DependencyDecision::of([], [], 'read');
        });

        $decision = new DecideDependencyChange(new ChangedPaths(new HardenedGit()), new RevisionFiles(new HardenedGit()), $language, $clock)->of($this->repository->path.'/.git', $head);

        self::assertSame([$identity, $comparisons], [$decision->identity, $made]);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->commit(ComposerFiles::sample());
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    private function commit(ComposerFiles $files): string
    {
        $head = '';
        foreach ($files->files()->files() as $file) {
            $head = $this->repository->commitFile($file->path, $file->contents);
        }

        return $head;
    }

    private function linkLockFileTo(string $target): string
    {
        unlink($this->repository->path.'/composer.lock');
        symlink($target, $this->repository->path.'/composer.lock');

        return $this->repository->commitFile('README.md', $target);
    }

    private function decide(string $head): DependencyDecision
    {
        $this->repository->checkout('main');
        $decide = new DecideDependencyChange(new ChangedPaths(new HardenedGit()), new RevisionFiles(new HardenedGit()), new PhpLanguage(LockedCommits::upstream(), ['symfony'], ['library']));

        return $decide->of($this->repository->path.'/.git', $head);
    }

    /**
     * @return list<string>
     */
    private function packagesOf(DependencyDecision $decision): array
    {
        return array_map(static fn (NewPackage $package): string => $package->name, $decision->newPackages);
    }
}
