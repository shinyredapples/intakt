<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\UseCase\RunBuildJob\BundleTrees;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\GitCommand;
use Intakt\Core\Git\Contract\GitEnvironment;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Tests\Core\HandBack\BuildHistory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(BundleTrees::class)]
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

    public function testACommitThatChangesAFileChangesTheFingerprint(): void
    {
        $this->history->commitFile('src.txt', "one\n", 'Add a file');
        $before = $this->fingerprint();
        $this->history->commitFile('src.txt', "two\n", 'Change the file');

        self::assertNotSame($before, $this->fingerprint());
    }

    public function testABundleGitReadsGivesAFingerprint(): void
    {
        $this->history->commitFile('src.txt', "one\n", 'Add a file');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->fingerprint());
    }

    public function testABundleWithoutAHeaderEndInItsLimitGivesTheEmptyFingerprint(): void
    {
        self::assertSame('', $this->trees()->fingerprintOf(str_repeat("x\n", 8_000_000), $this->history->work));
    }

    public function testABundleWithoutAHeaderEndInItsLimitIsReadInBoundedMemory(): void
    {
        $bundle = str_repeat("x\n", 8_000_000);
        $trees = $this->trees();
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $trees->fingerprintOf($bundle, $this->history->work);

        self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testABundleWhosePackGitCannotReadGivesTheEmptyFingerprint(): void
    {
        $tip = $this->history->commitFile('src.txt', "one\n", 'Add a file');

        self::assertSame('', $this->trees()->fingerprintOf("# v2 git bundle\n".$tip." refs/heads/task\n\nPACK-garbage", $this->history->work));
    }

    public function testABundleWhoseStartTheCloneLacksGivesTheEmptyFingerprint(): void
    {
        $this->history->commitFile('src.txt', "one\n", 'Add a file');
        $bundle = (string) file_get_contents($this->history->bundle('main..task'));

        self::assertSame('', $this->trees()->fingerprintOf($bundle, $this->history->folder));
    }

    public function testNoBundleGivesTheEmptyFingerprint(): void
    {
        self::assertSame('', $this->trees()->fingerprintOf(null, $this->history->work));
    }

    protected function setUp(): void
    {
        $this->history = new BuildHistory();
    }

    protected function tearDown(): void
    {
        $this->history->remove();
    }

    private function fingerprint(): string
    {
        return $this->trees()->fingerprintOf((string) file_get_contents($this->history->bundle('main..task')), $this->history->work);
    }

    private function trees(): BundleTrees
    {
        return new BundleTrees(new HardenedGit(), new Filesystem());
    }
}
