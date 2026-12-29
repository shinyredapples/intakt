<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\UseCase\RunBuildJob\BlobStream;
use Intakt\Core\Build\UseCase\RunBuildJob\BundleTrees;
use Intakt\Core\Build\UseCase\RunBuildJob\ChangedFiles;
use Intakt\Core\Build\UseCase\RunBuildJob\CloneHead;
use Intakt\Core\Build\UseCase\RunBuildJob\StrippedBlobs;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\GitCommand;
use Intakt\Core\Git\Contract\GitEnvironment;
use Intakt\Core\Git\Contract\GitStream;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Tests\Core\HandBack\BuildHistory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(BundleTrees::class)]
#[UsesClass(CloneHead::class)]
#[UsesClass(GitStream::class)]
#[UsesClass(ChangedFiles::class)]
#[UsesClass(StrippedBlobs::class)]
#[UsesClass(BlobStream::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(GitCommand::class)]
#[UsesClass(GitEnvironment::class)]
final class BundleTreesTest extends TestCase
{
    private BuildHistory $history;

    public function testAnEmptyCommitOnTheSameTreeKeepsTheFingerprint(): void
    {
        $this->history->commitFile('src.txt', "one\n", 'Add a file');
        $before = $this->fingerprint();
        $this->history->commit('Change nothing');

        self::assertSame($before, $this->fingerprint());
    }

    public function testAFirstEmptyCommitOnTheStartingTreeKeepsTheFingerprintOfNoBundle(): void
    {
        $before = $this->trees()->fingerprintOf(null, $this->history->inputClone());
        $this->history->commit('Change nothing');

        self::assertSame($before, $this->fingerprint());
    }

    public function testACommitThatChangesAFileChangesTheFingerprint(): void
    {
        $this->history->commitFile('src.txt', "one\n", 'Add a file');
        $before = $this->fingerprint();
        $this->history->commitFile('src.txt', "two\n", 'Change the file');

        self::assertNotSame($before, $this->fingerprint());
    }

    public function testACommitThatChangesOnlyWhitespaceKeepsTheFingerprint(): void
    {
        $this->history->commitFile('src.txt', "one\ntwo\n", 'Add a file');
        $before = $this->fingerprint();
        $this->history->commitFile('src.txt', "one \n\n\ttwo\n", 'Add a trailing space, a blank line and a tab');

        self::assertSame($before, $this->fingerprint());
    }

    public function testACommitThatAddsOnlyBlankLinesToAFileItAddsKeepsTheFingerprint(): void
    {
        $this->history->commitFile('src.txt', "one\n", 'Add a file');
        $before = $this->fingerprint();
        $this->history->commitFile('src.txt', "\none\n\n", 'Add blank lines');

        self::assertSame($before, $this->fingerprint());
    }

    public function testANewFileOfOnlyWhitespaceKeepsTheFingerprintOfNoBundle(): void
    {
        $this->history->commitFile('blank.txt', " \n\t\n\n", 'Add a file of only whitespace');

        self::assertSame('', $this->fingerprint());
    }

    public function testMovingAnAddedLineToTheEndOfItsFileChangesTheFingerprint(): void
    {
        $this->startFrom('src.txt', "one\ntwo\n");
        $this->history->commitFile('src.txt', "added\none\ntwo\n", 'Add a line on top');
        $before = $this->fingerprint();
        $this->history->commitFile('src.txt', "one\ntwo\nadded\n", 'Move the line to the end');

        self::assertNotSame($before, $this->fingerprint());
    }

    public function testWrappingALineAcrossTwoLinesKeepsTheFingerprint(): void
    {
        $this->history->commitFile('src.php', "run(one, two);\n", 'Add a call');
        $before = $this->fingerprint();
        $this->history->commitFile('src.php', "run(one,\n    two);\n", 'Wrap the call');

        self::assertSame($before, $this->fingerprint());
    }

    public function testATrackedFileReplacedByASubmodulePointerChangesTheFingerprint(): void
    {
        $this->startFrom('slot.txt', "tracked file\n");
        $start = $this->history->removeFile('slot.txt', 'Remove the file');
        $this->history->commitSubmodule('slot.txt', $start);

        self::assertNotSame('', $this->fingerprint());
    }

    public function testFilesUnderDeeplyNestedPathsAreReadInBoundedMemory(): void
    {
        $this->history->commitDeepFiles(4000, 200, 'Nest many files deeply');
        $bundle = (string) file_get_contents($this->history->bundle('main..task'));
        $trees = $this->trees();
        $clone = $this->history->inputClone();
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $trees->fingerprintOf($bundle, $clone);

        self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testTwoTipsWhoseFilesFitAloneButNotTogetherGiveTheEmptyFingerprint(): void
    {
        $this->history->commitDeepFiles(50, 200, 'Nest files deeply');
        $this->history->startBranch('second', 'main');
        $this->history->commitDeepFiles(50, 200, 'Nest the same files on a second tip');

        self::assertNotSame('', $this->fingerprintOf($this->history->bundle('task', '^main')));
        self::assertNotSame('', $this->fingerprintOf($this->history->bundle('second', '^main')));
        self::assertSame('', $this->fingerprintOf($this->history->bundle('task', 'second', '^main')));
    }

    public function testAThinBundleWhoseBasesOutgrowTheScratchLimitGivesTheEmptyFingerprint(): void
    {
        $base = random_bytes(72 * 1024 * 1024);
        $this->startFrom('base.bin', $base);
        $this->history->commitFile('base.bin', $base."x\n", 'Change the large file');
        $bundle = $this->history->bundle('main..task');

        self::assertLessThan(1024 * 1024, (int) filesize($bundle));
        self::assertSame('', $this->fingerprintOf($bundle));
    }

    public function testAChangeOfALineLongerThanGitsOutputChunksChangesTheFingerprint(): void
    {
        $this->history->commitFile('src.txt', str_repeat('a', 200_000)."\n", 'Add a long line');
        $before = $this->fingerprint();
        $this->history->commitFile('src.txt', str_repeat('a', 200_000)."b\n", 'Change its end');

        self::assertNotSame($before, $this->fingerprint());
    }

    public function testALineLongerThanGitsOutputChunksGivesTheSameFingerprintEachTime(): void
    {
        $this->history->commitFile('src.txt', str_repeat("a b\t", 100_000)."\n", 'Add a long line');
        $bundle = $this->history->bundle('main..task');

        self::assertSame($this->fingerprintOf($bundle), $this->fingerprintOf($bundle));
    }

    public function testABundleGitReadsGivesAFingerprint(): void
    {
        $this->history->commitFile('src.txt', "one\n", 'Add a file');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->fingerprint());
    }

    public function testABundleWithTwoTipsGivesAFingerprint(): void
    {
        $this->history->commitFile('src.txt', "one\n", 'Add a file');
        $this->history->startBranch('second', 'task');
        $this->history->commitFile('src.txt', "two\n", 'Change the file');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->fingerprintOf($this->history->bundle('task', 'second', '^main')));
    }

    public function testABundleWithEightTipsGivesAFingerprint(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->fingerprintOf($this->bundleOfTips(8)));
    }

    public function testABundleWithMoreThanEightTipsGivesTheEmptyFingerprint(): void
    {
        self::assertSame('', $this->fingerprintOf($this->bundleOfTips(9)));
    }

    public function testABundleWithoutAHeaderEndInItsLimitGivesTheEmptyFingerprint(): void
    {
        self::assertSame('', $this->trees()->fingerprintOf(str_repeat("x\n", 8_000_000), $this->history->inputClone()));
    }

    public function testABundleWithoutAHeaderEndInItsLimitIsReadInBoundedMemory(): void
    {
        $bundle = str_repeat("x\n", 8_000_000);
        $trees = $this->trees();
        $clone = $this->history->inputClone();
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $trees->fingerprintOf($bundle, $clone);

        self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testABundleWhosePackGitCannotReadGivesTheEmptyFingerprint(): void
    {
        $tip = $this->history->commitFile('src.txt', "one\n", 'Add a file');

        self::assertSame('', $this->trees()->fingerprintOf("# v2 git bundle\n".$tip." refs/heads/task\n\nPACK-garbage", $this->history->inputClone()));
    }

    public function testABundleWhoseStartTheCloneLacksGivesTheEmptyFingerprint(): void
    {
        $this->history->commitFile('src.txt', "one\n", 'Add a file');
        $bundle = (string) file_get_contents($this->history->bundle('main..task'));

        self::assertSame('', $this->trees()->fingerprintOf($bundle, $this->history->folder));
    }

    public function testNoBundleGivesTheEmptyFingerprint(): void
    {
        self::assertSame('', $this->trees()->fingerprintOf(null, $this->history->inputClone()));
    }

    protected function setUp(): void
    {
        $this->history = new BuildHistory();
    }

    protected function tearDown(): void
    {
        $this->history->remove();
    }

    private function startFrom(string $path, string $content): void
    {
        $this->history->checkout('main');
        $this->history->commitFile($path, $content, 'Start from a file');
        $this->history->push('main');
        $this->history->startBranch('task', 'main');
    }

    private function bundleOfTips(int $count): string
    {
        $branches = [];
        for ($tip = 1; $tip <= $count; ++$tip) {
            $this->history->startBranch('tip-'.$tip, 'main');
            $this->history->commitFile('src.txt', $tip."\n", 'Write '.$tip);
            $branches[] = 'tip-'.$tip;
        }

        return $this->history->bundle(...[...$branches, '^main']);
    }

    private function fingerprint(): string
    {
        return $this->fingerprintOf($this->history->bundle('main..task'));
    }

    private function fingerprintOf(string $bundle): string
    {
        return $this->trees()->fingerprintOf((string) file_get_contents($bundle), $this->history->inputClone());
    }

    private function trees(): BundleTrees
    {
        return new BundleTrees(new HardenedGit(), new Filesystem(), new ChangedFiles(), new StrippedBlobs(), new GitStream());
    }
}
