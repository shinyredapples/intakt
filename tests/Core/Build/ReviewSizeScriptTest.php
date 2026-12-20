<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Tests\Core\HandBack\BuildHistory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// The measure runs in the builder's session inside the job's container, so it is tested by running precheck.sh with sh in a clone, as the builder does.
#[CoversNothing]
final class ReviewSizeScriptTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../../../docker/job/precheck.sh';

    private BuildHistory $history;
    private string $main = '';

    public function testAChangeOfExactlyTheTargetIsAtOrBelowIt(): void
    {
        $this->history->commitFile('src.php', str_repeat('a', 120000)."\n", 'feat: build the task');

        $run = $this->whenTheSizeIsMeasured('120000');

        self::assertSame(0, $run->getExitCode());
        self::assertSame("review size: 120000 characters against main (code 120000, prose 0), at or below the target of 120000\n", $run->getOutput());
    }

    public function testAChangeOneCharacterAboveTheTargetIsAboveIt(): void
    {
        $this->history->commitFile('src.php', str_repeat('a', 120001)."\n", 'feat: build the task');

        $run = $this->whenTheSizeIsMeasured('120000');

        self::assertSame(1, $run->getExitCode());
        self::assertSame("review size: 120001 characters against main (code 120001, prose 0), above the target of 120000\n", $run->getOutput());
    }

    public function testStagedUnstagedAndNewFilesCountWithoutChangingTheIndexOrTheCheckout(): void
    {
        $this->history->commitFile('tracked.php', "one\n", 'feat: build the task');
        $this->write('tracked.php', "one\ntwo\n");
        $this->write('staged.php', "three\n");
        $this->git('add', 'staged.php');
        $this->write('new.php', "four\n");
        $status = $this->git('status', '--porcelain');

        $run = $this->whenTheSizeIsMeasured('100');

        self::assertSame("review size: 15 characters against main (code 15, prose 0), at or below the target of 100\n", $run->getOutput());
        self::assertSame($status, $this->git('status', '--porcelain'));
    }

    public function testAFileTheCheckoutIgnoresDoesNotCount(): void
    {
        $this->history->commitFile('.gitignore', "ignored.php\n", 'chore: ignore a file');
        $this->write('ignored.php', str_repeat('a', 50)."\n");

        $run = $this->whenTheSizeIsMeasured('100');

        self::assertSame("review size: 11 characters against main (code 11, prose 0), at or below the target of 100\n", $run->getOutput());
    }

    public function testARemovedLineOfCodeCountsLikeAnAddedOne(): void
    {
        $this->history->commitFile('src.php', "keep\ngone\n", 'feat: start');
        $this->main = $this->history->commit('feat: main moves on');
        $this->history->commitFile('src.php', "keep\n", 'feat: build the task');

        $run = $this->whenTheSizeIsMeasured('100');

        self::assertSame("review size: 4 characters against main (code 4, prose 0), at or below the target of 100\n", $run->getOutput());
    }

    public function testProseCountsItsChangedWordsAndNotTheUnchangedRestOfTheirLine(): void
    {
        $this->history->commitFile('docs/page.md', "A long unchanged line of prose around one word.\n", 'docs: start');
        $this->main = $this->history->commit('docs: main moves on');
        $this->history->commitFile('docs/page.md', "A long unchanged line of prose around a word.\n", 'docs: build the task');

        $run = $this->whenTheSizeIsMeasured('100');

        self::assertSame("review size: 4 characters against main (code 0, prose 4), at or below the target of 100\n", $run->getOutput());
    }

    public function testAMultibyteCharacterCountsOnceAndProseAndCodeAddUpToOneTotal(): void
    {
        $this->history->commitFile('notes.txt', "café\n", 'docs: build the task');
        $this->history->commitFile('src.php', "é\n", 'feat: build the task');

        $run = $this->whenTheSizeIsMeasured('5');

        self::assertSame(0, $run->getExitCode());
        self::assertSame("review size: 5 characters against main (code 1, prose 4), at or below the target of 5\n", $run->getOutput());
    }

    public function testCommitsOfAnEarlierBuildCountAndALaterMainDoesNot(): void
    {
        $this->history->commitFile('earlier.php', "earlier\n", 'feat: an earlier build');
        $this->history->checkout('main');
        $this->main = $this->history->commitFile('main.php', str_repeat('m', 500)."\n", 'feat: main moves on');
        $this->history->checkout('task');
        $this->write('now.php', "now\n");

        $run = $this->whenTheSizeIsMeasured('100');

        self::assertSame("review size: 10 characters against main (code 10, prose 0), at or below the target of 100\n", $run->getOutput());
    }

    public function testWithoutMainsCommitNothingIsMeasured(): void
    {
        $this->main = '';

        $run = $this->whenTheSizeIsMeasured('100');

        self::assertSame(2, $run->getExitCode());
        self::assertSame("review size: main's commit is not set, so nothing was measured\n", $run->getOutput());
    }

    public function testAMainThatSharesNoCommitWithTheCheckoutMeasuresNothing(): void
    {
        $this->main = str_repeat('0', 40);

        $run = $this->whenTheSizeIsMeasured('100');

        self::assertSame(2, $run->getExitCode());
        self::assertSame("review size: the checkout shares no commit with main, so nothing was measured\n", $run->getOutput());
    }

    #[TestWith([''])]
    #[TestWith(['0'])]
    #[TestWith(['012'])]
    #[TestWith(['-5'])]
    #[TestWith(['1e5'])]
    public function testATargetThatIsNoPositiveWholeNumberMeasuresNothing(string $target): void
    {
        $run = $this->whenTheSizeIsMeasured($target);

        self::assertSame(2, $run->getExitCode());
        self::assertSame("review size: the target is not a positive whole number of characters, so nothing was measured\n", $run->getOutput());
    }

    public function testAChangeAboveTheTargetLeavesThePrecheckWithoutTheSizeArgumentClean(): void
    {
        $this->history->commitFile('src.php', str_repeat('a', 200)."\n", 'feat: build the task');
        $this->write('PR.md', "feat: build the task\n");

        $run = new Process(['/bin/sh', self::SCRIPT], $this->history->work, [...$this->environment(), 'INTAKT_BUILD_BRANCH' => 'task', 'INTAKT_BUILD_BASE' => $this->main], timeout: 20);
        $run->run();

        self::assertSame("precheck clean\n", $run->getOutput());
    }

    protected function setUp(): void
    {
        $this->history = new BuildHistory();
        $this->main = $this->git('rev-parse', 'main');
    }

    protected function tearDown(): void
    {
        $this->history->remove();
    }

    private function write(string $path, string $content): void
    {
        new Filesystem()->dumpFile($this->history->work.'/'.$path, $content);
    }

    private function git(string ...$arguments): string
    {
        return trim(new Process(['git', ...$arguments], $this->history->work, $this->environment())->mustRun()->getOutput());
    }

    private function whenTheSizeIsMeasured(string $target): Process
    {
        $run = new Process(['/bin/sh', self::SCRIPT, 'size', $target], $this->history->work, $this->environment(), timeout: 20);
        $run->run();

        return $run;
    }

    /**
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        // As build.sh exports it, and without the host's git variables, which would point git at another repository; the ceiling keeps git from finding the test run's own repository above the folder.
        $environment = [
            'INTAKT_BUILD_MAIN' => '' === $this->main ? false : $this->main,
            'GIT_CEILING_DIRECTORIES' => $this->history->folder,
            'TMPDIR' => $this->history->folder,
        ];
        foreach (array_keys([...getenv(), ...$_ENV]) as $name) {
            if (is_string($name) && str_starts_with($name, 'GIT_') && 'GIT_CEILING_DIRECTORIES' !== $name) {
                $environment[$name] = false;
            }
        }

        return $environment;
    }
}
