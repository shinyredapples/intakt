<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Closure;
use Intakt\Gates\FoldersOnce;
use Intakt\Gates\GitCall;
use Intakt\Gates\HardenedGitCall;
use Intakt\Gates\Options;
use Intakt\Gates\OutputInParts;
use Intakt\Gates\PassedTree;
use Intakt\Gates\ProcessResult;
use Intakt\Gates\ProcessRunner;
use Intakt\Gates\TreeFingerprint;
use Intakt\Gates\TreeWalk;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

#[CoversClass(FoldersOnce::class)]
#[CoversClass(OutputInParts::class)]
#[CoversClass(PassedTree::class)]
#[CoversClass(TreeFingerprint::class)]
#[CoversClass(TreeWalk::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(HardenedGitCall::class)]
#[UsesClass(Options::class)]
#[UsesClass(ProcessResult::class)]
#[UsesClass(ProcessRunner::class)]
#[UsesClass(Workspace::class)]
final class PassedTreeWhileTheGatesRanTest extends PassedTreeTestCase
{
    /**
     * @param Closure(Sandbox, Sandbox): string $layOut
     */
    #[DataProvider('pathsThatCount')]
    public function testATreeLeftAloneWhileTheGatesRanRecordsAPass(Closure $layOut): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $layOut($root, $this->emptySandbox());

        self::assertTrue($this->treeStartedInTheNextSecond($root, $home)->recordPass());
        self::assertTrue($this->treeOnTheRealClock($root, $home)->hasPassed());
    }

    // Because moving a path leaves the times of what it holds, and of a link that leads to it, alone, only the path itself tells that the gates may have read the tree while it was away.
    /**
     * @param Closure(Sandbox, Sandbox): string $layOut
     */
    #[DataProvider('pathsThatCount')]
    public function testAPathMovedAwayAndBackWhileTheGatesRanRecordsNoPass(Closure $layOut): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $path = $layOut($root, $this->emptySandbox());
        $tree = $this->treeStartedInTheNextSecond($root, $home);

        rename($path, $path.'-aside');
        rename($path.'-aside', $path);

        self::assertFalse($tree->recordPass());
        self::assertFileDoesNotExist($root->root.'/.git/'.PassedTree::RECORD);
    }

    /**
     * @return iterable<string, array{Closure(Sandbox, Sandbox): string}>
     */
    public static function pathsThatCount(): iterable
    {
        yield 'a folder' => [static function (Sandbox $root, Sandbox $elsewhere): string {
            $root->write('src/Kept.php', "<?php\n");

            return $root->root.'/src';
        }];
        yield 'a folder above a tracked file under an ignored var/' => [static function (Sandbox $root, Sandbox $elsewhere): string {
            self::track($root, 'var/notes/example.md');

            return $root->root.'/var/notes';
        }];
        yield 'the folder behind a link above a tracked file' => [static function (Sandbox $root, Sandbox $elsewhere): string {
            self::track($root, 'var/notes/example.md');
            rename($root->root.'/var/notes', $elsewhere->root.'/notes');
            $root->symlink('var/notes', $elsewhere->root.'/notes');

            return $elsewhere->root.'/notes';
        }];
        yield 'a folder above the one a link leads to within the tree' => [static function (Sandbox $root, Sandbox $elsewhere): string {
            self::track($root, 'var/notes/example.md');
            mkdir($root->root.'/var/backing/parent', 0o777, true);
            rename($root->root.'/var/notes', $root->root.'/var/backing/parent/notes');
            $root->symlink('var/notes', $root->root.'/var/backing/parent/notes');

            return $root->root.'/var/backing/parent';
        }];
        yield 'a link part way along the route to a tracked folder' => [static fn (Sandbox $root, Sandbox $elsewhere): string => self::trackBehindTwoLinks($root, '../actual')];
        yield 'an absolute link part way along that route' => [static fn (Sandbox $root, Sandbox $elsewhere): string => self::trackBehindTwoLinks($root, $root->root.'/var/actual')];
        yield 'a folder on the route of a tracked link to a file' => [static fn (Sandbox $root, Sandbox $elsewhere): string => self::trackALinkToAFile($root)];
    }

    #[DataProvider('whetherTheFolderIsMissingToo')]
    public function testAMissingTargetOfATrackedFileLinkThatCameAndWentWhileTheGatesRanRecordsNoPass(bool $folderIsMissing): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $notes = self::trackALinkToAFile($root).'/notes';
        $remove = static function () use ($notes, $folderIsMissing): void {
            unlink($notes.'/example.md');
            if ($folderIsMissing) {
                rmdir($notes);
            }
        };
        $remove();
        $tree = $this->treeStartedInTheNextSecond($root, $home);

        $root->write('var/backing/parent/notes/example.md', "clean\n");
        $remove();

        self::assertFalse($tree->recordPass());
        self::assertFileDoesNotExist($root->root.'/.git/'.PassedTree::RECORD);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function whetherTheFolderIsMissingToo(): iterable
    {
        yield 'only the file' => [false];
        yield 'the folder on its way too' => [true];
    }

    public function testATrackedFileLinkWhoseTargetStaysMissingWhileTheGatesRanRecordsAPass(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        unlink(self::trackALinkToAFile($root).'/notes/example.md');

        self::assertTrue($this->treeStartedInTheNextSecond($root, $home)->recordPass());
        self::assertTrue($this->treeOnTheRealClock($root, $home)->hasPassed());
    }

    public function testAFileThatCameAndWentWhileTheGatesRanRecordsNoPass(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $root->write('src/Kept.php', "<?php\n");
        $tree = $this->treeStartedInTheNextSecond($root, $home);

        $root->write('src/Extra.php', "<?php\n");
        unlink($root->root.'/src/Extra.php');

        self::assertFalse($tree->recordPass());
        self::assertFileDoesNotExist($root->root.'/.git/'.PassedTree::RECORD);
    }

    public function testATreeEditedAfterTheFingerprintWasTakenRecordsNoPass(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $tree = $this->tree($root, $home);

        $root->write('README.md', "edited while the gates ran\n");

        self::assertFalse($tree->recordPass());
        self::assertFileDoesNotExist($root->root.'/.git/'.PassedTree::RECORD);
    }

    // Because the gates may have read the edited bytes, a file back as it was by the end of the run still records nothing.
    public function testAFileEditedAndRestoredWhileTheGatesRanRecordsNoPass(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $tree = PassedTree::before($this->fingerprint($root, $home), new MockClock());

        $root->write('README.md', "edited while the gates ran\n");
        $root->write('README.md', "base\n");

        self::assertFalse($tree->recordPass());
        self::assertFileDoesNotExist($root->root.'/.git/'.PassedTree::RECORD);
    }

    // Because var/notes leads through the link var/backing/alias, the folder it ends in has no ancestor that is the alias.
    private static function trackBehindTwoLinks(Sandbox $root, string $aliasTarget): string
    {
        self::track($root, 'var/notes/example.md');
        mkdir($root->root.'/var/actual');
        mkdir($root->root.'/var/backing');
        rename($root->root.'/var/notes', $root->root.'/var/actual/notes');
        $root->symlink('var/backing/alias', $aliasTarget);
        $root->symlink('var/notes', 'backing/alias/notes');

        return $root->root.'/var/backing/alias';
    }

    private static function trackALinkToAFile(Sandbox $root): string
    {
        $root->write('var/backing/parent/notes/example.md', "clean\n");
        $root->symlink('var/example.md', 'backing/parent/notes/example.md');
        $root->git('add', '--force', 'var/example.md');
        $root->commitAll('docs: track a link to a note under var');

        return $root->root.'/var/backing/parent';
    }

    // Because a change made while the gates ran shows only against files that were settled before, the run starts on the real clock, in the second after the last write.
    private function treeStartedInTheNextSecond(Sandbox $root, Sandbox $home): PassedTree
    {
        $clock = new NativeClock();
        $clock->sleep(1.02 - (float) $clock->now()->format('0.u'));

        return PassedTree::before($this->fingerprint($root, $home), $clock);
    }

    // Because a pass recorded on the real clock stands only for its UTC day, its lookup reads the real clock too, so a run near midnight UTC finds it.
    private function treeOnTheRealClock(Sandbox $root, Sandbox $home): PassedTree
    {
        return PassedTree::before($this->fingerprint($root, $home), new NativeClock());
    }
}
