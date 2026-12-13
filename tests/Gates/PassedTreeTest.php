<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Closure;
use DateTimeZone;
use Intakt\Gates\FoldersOnce;
use Intakt\Gates\FullReport;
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
use Symfony\Component\Process\Process;
use UnexpectedValueException;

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
final class PassedTreeTest extends PassedTreeTestCase
{
    public function testASecondCheckOfAnIdenticalTreeReusesThePassedResult(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();

        $this->pass($root, $home);

        self::assertTrue($this->tree($root, $home)->hasPassed());
    }

    public function testATreeWithoutAPassIsNotReused(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();

        self::assertFalse($this->tree($root, $home)->hasPassed());
    }

    public function testATreeThatIgnoresVarStillRecordsAndReusesAPass(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $root->write('.gitignore', "/var/\n");
        $root->commitAll('chore: ignore var');

        $this->pass($root, $home);

        self::assertTrue($this->tree($root, $home)->hasPassed());
    }

    public function testATrackedFileEditedAfterTheFingerprintAndBeforeTheLookupRunsTheCheckAgain(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $this->pass($root, $home);
        $tree = $this->tree($root, $home);

        $root->write('README.md', "edited\n");

        self::assertFalse($tree->hasPassed());
    }

    public function testAnEditStagedInTheIndexRunsTheCheckAgainAndLeavesTheIndexAlone(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $this->pass($root, $home);
        $root->write('README.md', "staged\n");
        $root->git('add', 'README.md');
        $before = $root->git('diff', '--cached', '--name-only')->output;

        self::assertFalse($this->tree($root, $home)->hasPassed());
        self::assertSame("README.md\n", $before);
        self::assertSame($before, $root->git('diff', '--cached', '--name-only')->output);
    }

    public function testAStagedEditWhoseWorkingFileIsBackAsBeforeChangesTheFingerprint(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $fingerprint = $this->fingerprint($root, $home, '--fast');
        $before = $fingerprint->taken();

        $root->write('README.md', "staged\n");
        $root->git('add', 'README.md');
        $root->write('README.md', "base\n");

        self::assertNotNull($before);
        self::assertNotSame($before, $fingerprint->taken());
    }

    public function testTakingTheFingerprintStoresNoObjectInGit(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $root->write('draft.txt', "discarded draft\n");
        $object = trim($root->git('hash-object', 'draft.txt')->output);

        self::assertNotNull($this->fingerprint($root, $home)->taken());
        self::assertFalse($root->git('cat-file', '-e', $object)->succeeded());
    }

    public function testTheFilesTheCheckWritesKeepThePassedResult(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $root->write('.phpunit.cache/test-results', "{}\n");
        $root->write('config/reference.php', "<?php\n");
        $this->pass($root, $home);

        $root->write(FullReport::FOLDER.'/report-0123456789abcdef.json', "{}\n");
        $root->write('var/cache/test/container.php', "<?php\n");
        $root->write('.phpunit.cache/test-results', "{\"version\":2}\n");
        $root->write('config/reference.php', "<?php // dumped again\n");

        self::assertTrue($this->tree($root, $home)->hasPassed());
    }

    // Because such a tree hands the report to its gates as a file to judge, the report each run writes before its record is a change.
    public function testATreeThatDoesNotIgnoreTheFolderOfTheCheckKeepsNoRecord(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $root->write('.gitignore', "/vendor/\n");
        $root->commitAll('chore: stop ignoring var');
        $tree = $this->tree($root, $home);

        $root->write(FullReport::FOLDER.'/report-0123456789abcdef.json', "{}\n");

        self::assertFalse($tree->recordPass());
        self::assertFileDoesNotExist($root->root.'/.git/'.PassedTree::RECORD);
    }

    // Because the record lies in git's own folder, no file under var/check is ever written or deleted for it.
    #[DataProvider('filesUnderTheFolderOfTheCheck')]
    public function testAPassIsRecordedAndReusedWithoutTouchingTheFolderOfTheCheck(bool $tracked, bool $nested): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $file = FullReport::FOLDER.'/passed.json';
        $record = '{"fingerprint":"'.str_repeat('0', 64).'","day":"2026-01-01"}'."\n";
        $root->write($file, $record);
        if ($tracked) {
            $root->git('add', '--force', $file);
            $root->commitAll('docs: track a file');
        }
        if ($nested) {
            $root->git('init', '--quiet', FullReport::FOLDER);
        }
        $before = scandir($root->root.'/'.FullReport::FOLDER);

        $this->pass($root, $home);

        self::assertTrue($this->tree($root, $home)->hasPassed());
        self::assertSame($record, file_get_contents($root->root.'/'.$file));
        self::assertSame($before, scandir($root->root.'/'.FullReport::FOLDER));
        self::assertSame([$root->root.'/.git/'.PassedTree::RECORD], glob($root->root.'/.git/'.PassedTree::RECORD.'*'));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function filesUnderTheFolderOfTheCheck(): iterable
    {
        yield 'ignored' => [false, false];
        yield 'tracked' => [true, false];
        yield 'in a nested checkout' => [false, true];
    }

    public function testALinkedWorktreeKeepsItsRecordInItsOwnGitFolder(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $worktree = $this->emptySandbox();
        $root->git('worktree', 'add', '--quiet', '--detach', $worktree->root);

        $this->pass($worktree, $home);

        self::assertTrue($this->tree($worktree, $home)->hasPassed());
        self::assertFileExists($root->root.'/.git/worktrees/'.basename($worktree->root).'/'.PassedTree::RECORD);
        self::assertFalse($this->tree($root, $home)->hasPassed());
    }

    /**
     * @param Closure(Sandbox): mixed $point
     */
    #[DataProvider('waysToAGitFolderInTheTree')]
    public function testAGitFolderElsewhereInTheCheckedTreeKeepsNoRecord(Closure $point): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        rename($root->root.'/.git', $root->root.'/repository');
        $point($root);

        self::assertNotNull($this->fingerprint($root, $home)->taken());
        self::assertFalse($this->tree($root, $home)->recordPass());
        self::assertFileDoesNotExist($root->root.'/repository/'.PassedTree::RECORD);
    }

    /**
     * @param Closure(Sandbox, Sandbox): string $layOut
     */
    #[DataProvider('gitFoldersThatHoldAFileOfTheProject')]
    public function testAGitFolderThatCannotBeToldApartLeavesTheProjectsFileAlone(Closure $layOut): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $file = $layOut($root, $this->emptySandbox());
        file_put_contents($file, "project data\n");
        $root->git('add', '--all');

        self::assertNotNull($this->fingerprint($root, $home)->taken());
        self::assertFalse($this->tree($root, $home)->recordPass());
        self::assertSame("project data\n", file_get_contents($file));
    }

    /**
     * @return iterable<string, array{Closure(Sandbox, Sandbox): string}>
     */
    public static function gitFoldersThatHoldAFileOfTheProject(): iterable
    {
        yield 'the checked folder itself' => [static function (Sandbox $root, Sandbox $elsewhere): string {
            foreach (array_diff((array) scandir($root->root.'/.git'), ['.', '..']) as $name) {
                rename($root->root.'/.git/'.$name, $root->root.'/'.$name);
            }
            rmdir($root->root.'/.git');
            $root->write('.git', "gitdir: .\n");

            return $root->root.'/'.PassedTree::RECORD;
        }];
        yield 'a folder whose name ends in a newline, beside one without it' => [static function (Sandbox $root, Sandbox $elsewhere): string {
            rename($root->root.'/.git', $elsewhere->root."/other\n");
            $root->symlink('.git', $elsewhere->root."/other\n");
            mkdir($elsewhere->root.'/other');

            return $elsewhere->root.'/other/'.PassedTree::RECORD;
        }];
    }

    /**
     * @return iterable<string, array{Closure(Sandbox): mixed}>
     */
    public static function waysToAGitFolderInTheTree(): iterable
    {
        yield 'a link' => [static fn (Sandbox $root) => $root->symlink('.git', 'repository')];
        yield 'a file that names it' => [static fn (Sandbox $root) => $root->write('.git', "gitdir: repository\n")];
    }

    #[DataProvider('whatTheRecordCannotReplace')]
    public function testAGitFolderThatTakesNoRecordKeepsNone(bool $isFolder): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $record = $root->root.'/.git/'.PassedTree::RECORD;
        if ($isFolder) {
            mkdir($record);
        } else {
            $this->skipWhenPermissionsAreIgnored();
            chmod($root->root.'/.git', 0o555);
        }

        try {
            self::assertFalse($this->tree($root, $home)->recordPass());
            self::assertFalse($this->tree($root, $home)->hasPassed());
            self::assertSame($isFolder ? [$record] : [], glob($record.'*'));
        } finally {
            chmod($root->root.'/.git', 0o755);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function whatTheRecordCannotReplace(): iterable
    {
        yield 'a folder at its path' => [true];
        yield 'a folder that cannot be written' => [false];
    }

    public function testARecordOfAnEarlierPassIsReplaced(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $this->pass($root, $home);
        $root->write('README.md', "edited\n");

        $this->pass($root, $home);

        self::assertTrue($this->tree($root, $home)->hasPassed());
    }

    // Another process retargets the link, because PHP drops its own realpath cache entries when it changes a link itself; only clearstatcache(true) drops those of a link changed elsewhere.
    public function testALinkPartWayToALinkedFileRetargetedByAnotherProcessRunsTheCheckAgain(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $elsewhere = $this->emptySandbox();
        $elsewhere->write('old.md', "old\n");
        $elsewhere->write('new.md', "new\n");
        $elsewhere->symlink('alias', 'old.md');
        $root->symlink('notes.md', $elsewhere->root.'/alias');
        $this->pass($root, $home);
        $lookup = $this->tree($root, $home);

        new Process([PHP_BINARY, '-r', 'symlink("new.md", $argv[1]."/next"); rename($argv[1]."/next", $argv[1]."/alias");', $elsewhere->root])->mustRun();

        self::assertFalse($lookup->hasPassed());
    }

    public function testALinkThatLeadsBackIntoItsOwnFolderGivesNoFingerprint(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $root->write('src/Kept.php', "<?php\n");
        $root->symlink('src/back', $root->root);

        self::assertNull($this->fingerprint($root, $home)->taken());
    }

    public function testTwoLinksToTheSameFolderStillGiveAFingerprint(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $shared = $this->emptySandbox()->root;
        $root->symlink('first', $shared);
        $root->symlink('second', $shared);

        self::assertNotNull($this->fingerprint($root, $home)->taken());
    }

    public function testAFolderWhoseLinksLeadInALoopIsRefused(): void
    {
        $root = $this->emptySandbox();
        mkdir($root->root.'/var');
        $root->symlink('var/notes', 'loop');
        $root->symlink('var/loop', 'notes');
        $real = (string) realpath($root->root);

        try {
            iterator_to_array(new TreeWalk([], null)->folderAlone($real.'/var/notes', 'var/notes', $real));
            self::fail('a loop of links was followed');
        } catch (UnexpectedValueException $refused) {
            self::assertStringContainsString('leads back into itself', $refused->getMessage());
        }
    }

    public function testAFolderWhoseLinkLeadsNowhereIsRefused(): void
    {
        $root = $this->emptySandbox();
        mkdir($root->root.'/var');
        $root->symlink('var/notes', 'missing/notes');
        $real = (string) realpath($root->root);

        $this->expectException(UnexpectedValueException::class);

        iterator_to_array(new TreeWalk([], null)->folderAlone($real.'/var/notes', 'var/notes', $real));
    }

    // Because reading a record of any size whole would exhaust the memory before a gate starts, a process with little memory still has to answer.
    public function testARecordFarLargerThanAFingerprintIsNotReusedAndNotReadWhole(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $record = fopen($root->root.'/.git/'.PassedTree::RECORD, 'w');
        self::assertIsResource($record);
        ftruncate($record, 256 * 1024 * 1024);
        fclose($record);
        $home->write('answer.php', '<?php require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).'; echo '.PassedTree::class.'::before(new '.TreeFingerprint::class.'($argv[1], $argv[2], '.Options::class.'::fromArguments([]), []))->hasPassed() ? "reused" : "not reused";');

        $answer = $home->run('php', '-d', 'memory_limit=64M', $home->root.'/answer.php', $root->root, $home->root);

        self::assertSame('not reused', $answer->output, $answer->errors);
    }

    public function testOtherGateOptionsRunTheCheckAgain(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $this->pass($root, $home, '--only=dashes');

        self::assertFalse($this->tree($root, $home)->hasPassed());
        self::assertFalse($this->tree($root, $home, '--only=dashes', '--fast')->hasPassed());
        self::assertTrue($this->tree($root, $home, '--only=dashes')->hasPassed());
    }

    public function testAskingForReuseKeepsThePassOfARunThatDidNotAsk(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $this->pass($root, $home, '--only=dashes');

        self::assertTrue($this->tree($root, $home, '--only=dashes', '--reuse')->hasPassed());
    }

    public function testAChangedEnvironmentVariableRunsTheCheckAgain(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $this->pass($root, $home);

        $tree = PassedTree::before(new TreeFingerprint($root->root, $home->root, Options::fromArguments([]), [...self::ENVIRONMENT, 'INTAKT_TEST_WORKERS' => '0']), $this->settledClock());

        self::assertFalse($tree->hasPassed());
    }

    public function testAnUnchangedShallowHistoryStillReusesThePass(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        self::makeShallow($root);
        $this->pass($root, $home);

        self::assertTrue($this->tree($root, $home)->hasPassed());
    }

    public function testATreeWithoutGitIsNeverReused(): void
    {
        $root = $this->emptySandbox();
        $root->write('README.md', "base\n");
        $root->write(FullReport::FOLDER.'/.keep', '');
        $home = $this->home();

        self::assertFalse($this->tree($root, $home)->recordPass());
        self::assertFalse($this->tree($root, $home)->hasPassed());
    }

    public function testAnUnreadableFileGivesNoFingerprint(): void
    {
        $this->skipWhenPermissionsAreIgnored();
        [$root, $home] = $this->checkedTreeAndHome();
        $root->write('secret.txt', "unreadable\n");
        chmod($root->root.'/secret.txt', 0o000);

        try {
            self::assertNull($this->fingerprint($root, $home)->taken());
            self::assertFalse($this->tree($root, $home)->recordPass());
        } finally {
            chmod($root->root.'/secret.txt', 0o644);
        }
    }

    public function testATreeWithMoreEntriesThanTheFingerprintHoldsGivesNoFingerprintAndRecordsNoPass(): void
    {
        [$root] = $this->checkedTreeAndHome();

        // Because the folder itself, README.md and .gitignore count, and .git and var do not.
        self::assertNotNull($this->fingerprintOfAtMost(3, $root)->taken());
        $this->assertGivesNothingToReuse($this->fingerprintOfAtMost(2, $root));
    }

    public function testATreeWithFewEntriesButLongPathsGivesNoFingerprintAndRecordsNoPass(): void
    {
        [$root] = $this->checkedTreeAndHome();
        $within = $this->fingerprintOfAtMostBytes(1_000, $root);
        self::assertNotNull($within->taken());

        $folder = $root->root.'/'.str_repeat('a', 200).'/'.str_repeat('b', 200);
        mkdir($folder, 0o777, true);
        touch($folder.'/'.str_repeat('c', 200));

        $this->assertGivesNothingToReuse($within);
    }

    public function testATreeOfExactlyTheBytesTheFingerprintHoldsGivesAFingerprintAndOneByteLessGivesNone(): void
    {
        [$root] = $this->checkedTreeAndHome();
        [$refused, $bytes] = [0, 2_000];

        while ($bytes - $refused > 1) {
            $most = intdiv($refused + $bytes, 2);
            null === $this->fingerprintOfAtMostBytes($most, $root)->taken() ? $refused = $most : $bytes = $most;
        }

        // Because the search ends between a limit that holds the tree and one byte less, the limit is the tree's own size.
        self::assertNotNull($this->fingerprintOfAtMostBytes($bytes, $root)->taken());
        self::assertNull($this->fingerprintOfAtMostBytes($bytes - 1, $root)->taken());

        rename($root->root.'/README.md', $root->root.'/READMEE.md');

        self::assertNull($this->fingerprintOfAtMostBytes($bytes, $root)->taken());
        self::assertNotNull($this->fingerprintOfAtMostBytes($bytes + 1, $root)->taken());
    }

    public function testATreeWhoseStagedListingIsLongerThanTheFingerprintHoldsGivesNoFingerprintAndRecordsNoPass(): void
    {
        [$root] = $this->checkedTreeAndHome();
        $within = $this->fingerprintOfAtMostBytes(2_000, $root);
        self::assertNotNull($within->taken());

        // Staged only, so the walk finds none of these paths and nothing but the listing is long.
        $blob = trim($root->git('rev-parse', 'HEAD:README.md')->output);
        foreach (range(1, 12) as $number) {
            $root->git('update-index', '--add', '--cacheinfo', '100644,'.$blob.','.str_repeat('a', 200).'/'.$number);
        }

        $this->assertGivesNothingToReuse($within);
        self::assertNotNull($this->fingerprintOfAtMostBytes(10_000, $root)->taken());
    }

    public function testATreeWhoseShallowBoundaryIsLongerThanTheFingerprintHoldsGivesNoFingerprintAndRecordsNoPass(): void
    {
        [$root] = $this->checkedTreeAndHome();
        $boundary = str_repeat(trim($root->git('rev-parse', 'HEAD')->output)."\n", 100);
        file_put_contents($root->root.'/.git/shallow', $boundary);
        $beyond = $this->fingerprintOfAtMostBytes(2_000, $root);

        $this->assertGivesNothingToReuse($beyond);
        self::assertNotNull($this->fingerprintOfAtMostBytes(10_000, $root)->taken());
    }

    // Because every folder above a listed path is held to read it once, also above paths that are gone, a few deep ones would fill the memory that the listing itself does not.
    public function testManyFoldersAboveMissingPathsGiveNoFingerprintAndRecordNoPass(): void
    {
        [$root] = $this->checkedTreeAndHome();
        $blob = trim($root->git('rev-parse', 'HEAD:README.md')->output);
        foreach (['one', 'two'] as $name) {
            $root->git('update-index', '--add', '--cacheinfo', '100644,'.$blob.',var/'.str_repeat($name.'/', 100).'gone.md');
        }

        self::assertNotNull($this->fingerprintOfAtMostBytes(200_000, $root)->taken());
        $this->assertGivesNothingToReuse($this->fingerprintOfAtMostBytes(20_000, $root));
    }

    public function testAnUntrackedFileUnderAVarThatIsNotIgnoredCountsThoughTheRestOfTheListingIsNotRead(): void
    {
        [$root] = $this->checkedTreeAndHome();
        self::leaveVarIn($root);
        $fingerprint = $this->fingerprintOfAtMostBytes(2_000, $root);
        $before = $fingerprint->taken();

        $root->write('var/notes.md', "edited\n");

        self::assertNotNull($before);
        self::assertNotNull($fingerprint->taken());
        self::assertNotSame($before, $fingerprint->taken());
    }

    public function testAPassIsReusedOnTheUtcDayItWasRecordedOnAndNotTheDayAfter(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $clock = new MockClock('tomorrow 01:00', 'UTC');
        self::assertTrue(PassedTree::before($this->fingerprint($root, $home), $clock)->recordPass());

        $clock->modify('22:59:59');
        self::assertTrue(PassedTree::before($this->fingerprint($root, $home), $clock)->hasPassed());

        $clock->modify('+1 day');
        self::assertFalse(PassedTree::before($this->fingerprint($root, $home), $clock)->hasPassed());
    }

    public function testALookupThatCrossesMidnightUtcBetweenItsStartAndItsAnswerReusesNothing(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $clock = new MockClock('tomorrow 01:00', 'UTC');
        self::assertTrue(PassedTree::before($this->fingerprint($root, $home), $clock)->recordPass());

        $clock->modify('23:59:58');
        $lookup = PassedTree::before($this->fingerprint($root, $home), $clock);
        $clock->modify('+5 seconds');

        self::assertFalse($lookup->hasPassed());
    }

    public function testARecordOfAnotherFingerprintIsNotReused(): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $root->write('.git/'.PassedTree::RECORD, '{"fingerprint":"'.str_repeat('0', 64).'","day":"'.$this->settledClock()->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d').'"}'."\n");

        self::assertFalse($this->tree($root, $home)->hasPassed());
    }

    // Because the home is the checked tree here, only the entries of that one tree count.
    private function fingerprintOfAtMost(int $entries, Sandbox $root): TreeFingerprint
    {
        return new TreeFingerprint($root->root, $root->root, Options::fromArguments([]), self::ENVIRONMENT, mostEntries: $entries);
    }

    private function assertGivesNothingToReuse(TreeFingerprint $fingerprint): void
    {
        $tree = PassedTree::before($fingerprint, $this->settledClock());

        self::assertNull($fingerprint->taken());
        self::assertFalse($tree->recordPass());
        self::assertFalse($tree->hasPassed());
        self::assertFileDoesNotExist($fingerprint->root.'/.git/'.PassedTree::RECORD);
    }

    private function fingerprintOfAtMostBytes(int $bytes, Sandbox $root): TreeFingerprint
    {
        return new TreeFingerprint($root->root, $root->root, Options::fromArguments([]), self::ENVIRONMENT, mostBytes: $bytes);
    }
}
