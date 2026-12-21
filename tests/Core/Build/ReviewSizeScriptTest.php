<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Tests\Core\HandBack\BuildHistory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->history->commitFile('src.php', str_repeat('a', 119881)."\n", 'feat: build the task');

        $run = $this->whenTheSizeIsMeasured('120000');

        self::assertSame(0, $run->getExitCode());
        self::assertSame("review size: 120000 characters against main (code 120000, prose 0), at or below the target of 120000\n", $run->getOutput());
    }

    public function testAChangeOneCharacterAboveTheTargetIsAboveIt(): void
    {
        $this->history->commitFile('src.php', str_repeat('a', 119882)."\n", 'feat: build the task');

        $run = $this->whenTheSizeIsMeasured('120000');

        self::assertSame(1, $run->getExitCode());
        self::assertSame("review size: 120001 characters against main (code 120001, prose 0), above the target of 120000\n", $run->getOutput());
    }

    /**
     * @return iterable<string, array{array{string, string, string}, string, int}>
     */
    public static function loopCounts(): iterable
    {
        $page = str_repeat('x', 2000)."\n".str_repeat('one ', 200);

        yield 'a new file of 2400 lines of 49 characters' => [['file.php', '', str_repeat(str_repeat('x', 49)."\n", 2400)], '', 122525];
        yield 'a new file of 2400 lines of 50 characters' => [['file.php', '', str_repeat(str_repeat('x', 50)."\n", 2400)], '', 124925];
        yield 'a new file of 4000 lines of 49 characters' => [['file.php', '', str_repeat(str_repeat('x', 49)."\n", 4000)], '', 204125];
        yield 'an edit of one line of code' => [['file.php', "<?php\n\nreturn 1;\n", "<?php\n\nreturn 2;\n"], '', 140];
        yield 'an edit of prose in a markdown file, as a word diff' => [['page.md', $page."cat end\n", $page."dog end\n"], '', 1328];
        yield 'the same edit in a text file, as a plain diff' => [['page.txt', $page."cat end\n", $page."dog end\n"], '', 3729];
        yield 'a new file at the target' => [['src.php', '', str_repeat('a', 119881)."\n"], '', 120000];
        yield 'a new file one character above the target' => [['src.php', '', str_repeat('a', 119882)."\n"], '', 120001];
        yield 'a new file of 40000 short lines' => [['file.php', '', str_repeat("xxx\n", 40000)], '', 200126];
        yield 'a new file marked -diff' => [['file.gen', '', str_repeat("abcdefghij\n", 12000)], "*.gen -diff\n", 144126];
        yield 'a new file with LF at the target' => [['src.php', '', str_repeat('a', 119881)."\n"], '', 120000];
        yield 'a new file with CRLF at the target' => [['src.php', '', str_repeat('a', 119881)."\r\n"], '', 120001];
        yield 'a short file with LF' => [['file.php', '', "abcde\n"], '', 127];
        yield 'a short file with CRLF' => [['file.php', '', "abcde\r\n"], '', 128];
    }

    /**
     * @param array{string, string, string} $change
     */
    #[DataProvider('loopCounts')]
    public function testTheMeasureEqualsTheLoopsCountOfTheRenderedDiff(array $change, string $attributes, int $expected): void
    {
        [$path, $before, $after] = $change;
        if ('' !== $attributes) {
            $this->main = $this->history->commitFile('.gitattributes', $attributes, 'chore: attributes');
        }
        if ('' !== $before) {
            $this->main = $this->history->commitFile($path, $before, 'feat: start');
        }
        $this->write($path, $after);

        $run = $this->whenTheSizeIsMeasured('1000000');

        self::assertSame(0, $run->getExitCode());
        self::assertStringContainsString('review size: '.$expected.' characters', $run->getOutput());
    }

    #[TestWith(['-]'])]
    #[TestWith(['+}'])]
    #[TestWith(['[-'])]
    #[TestWith(['{+'])]
    public function testAMarkdownContextLineHoldingAWordDiffDelimiterStaysWhole(string $delimiter): void
    {
        $this->main = $this->history->commitFile('page.md', str_repeat('x', 480).$delimiter."\ncat\n", 'docs: start');
        $this->write('page.md', str_repeat('x', 480).$delimiter."\ndog\n");
        $this->write('src.php', str_repeat('a', 119357)."\n");

        $run = $this->whenTheSizeIsMeasured('120000');

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('review size: 120079 characters', $run->getOutput());
    }

    #[TestWith([401])]
    #[TestWith([402])]
    #[TestWith([480])]
    public function testAPlainMarkdownContextLineLongerThan400CharactersCountsAs403(int $length): void
    {
        $this->main = $this->history->commitFile('page.md', str_repeat('x', $length)."\ncat\n", 'docs: start');
        $this->write('page.md', str_repeat('x', $length)."\ndog\n");
        $this->write('src.php', str_repeat('a', 119359)."\n");

        $run = $this->whenTheSizeIsMeasured('120000');

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('review size: 120002 characters', $run->getOutput());
    }

    public function testAMarkdownContextLineOf400MultibyteCharactersStaysWhole(): void
    {
        $this->main = $this->history->commitFile('page.md', str_repeat('é', 400)."\ncat\n", 'docs: start');
        $this->write('page.md', str_repeat('é', 400)."\ndog\n");

        $run = $this->whenTheSizeIsMeasured('1000');

        self::assertStringContainsString('review size: 521 characters', $run->getOutput());
    }

    public function testAnEmbeddedDiffHeaderLineInMarkdownDoesNotEndTheHunk(): void
    {
        $embedded = "diff --git a/example b/example\n";
        $this->main = $this->history->commitFile('page.md', $embedded.str_repeat('x', 480)."\ncat\n", 'docs: start');
        $this->write('page.md', $embedded.str_repeat('x', 480)."\ndog\n");

        $run = $this->whenTheSizeIsMeasured('1000');

        self::assertStringContainsString('review size: 555 characters', $run->getOutput());
    }

    public function testAnEmbeddedDiffHeaderFollowedByAnIndexLineDoesNotEndTheHunk(): void
    {
        $embedded = "diff --git a/example b/example\nindex 1111111..2222222 100644\n";
        $this->main = $this->history->commitFile('page.md', $embedded.str_repeat('x', 480)."\ncat\n", 'docs: start');
        $this->write('page.md', $embedded.str_repeat('x', 480)."\ndog\n");

        $run = $this->whenTheSizeIsMeasured('1000');

        self::assertStringContainsString('review size: 585 characters', $run->getOutput());
    }

    public function testAPureRenameCountsAsGitRendersIt(): void
    {
        $this->main = $this->history->commitFile('first.php', str_repeat('b', 61000)."\n", 'feat: start');
        $this->git('mv', 'first.php', 'second.php');

        $run = $this->whenTheSizeIsMeasured('120000');

        self::assertSame(0, $run->getExitCode());
        self::assertSame("review size: 101 characters against main (code 101, prose 0), at or below the target of 120000\n", $run->getOutput());
    }

    public function testTheMeasureUsesTheAbbreviationWidthOfTheClone(): void
    {
        $this->git('config', 'core.abbrev', '12');
        $this->write('file.php', "abcde\n");

        $run = $this->whenTheSizeIsMeasured('1000');

        self::assertStringContainsString('review size: 137 characters', $run->getOutput());
    }

    public function testAnIgnoredFileAddedWithForceCountsAndAnIgnoredUntrackedOneDoesNot(): void
    {
        $this->main = $this->history->commitFile('.gitignore', "*.php\n", 'chore: ignore php');
        $this->write('file.php', "abcde\n");
        $this->write('other.php', "abcde\n");
        $this->git('add', '-f', 'file.php');
        $status = $this->git('status', '--porcelain');

        $run = $this->whenTheSizeIsMeasured('1000000');

        self::assertStringContainsString('review size: 127 characters', $run->getOutput());
        self::assertSame($status, $this->git('status', '--porcelain'));
    }

    public function testStagedUnstagedAndNewFilesCountWithoutChangingTheIndexOrTheCheckout(): void
    {
        $this->history->commitFile('tracked.php', "one\n", 'feat: build the task');
        $this->write('tracked.php', "one\ntwo\n");
        $this->write('staged.php', "three\n");
        $this->git('add', 'staged.php');
        $this->write('new.php', "four\n");
        $status = $this->git('status', '--porcelain');

        $run = $this->whenTheSizeIsMeasured('1000');

        self::assertSame("review size: 397 characters against main (code 397, prose 0), at or below the target of 1000\n", $run->getOutput());
        self::assertSame($status, $this->git('status', '--porcelain'));
    }

    public function testAFileTheCheckoutIgnoresDoesNotCount(): void
    {
        $this->history->commitFile('.gitignore', "ignored.php\n", 'chore: ignore a file');
        $this->write('ignored.php', str_repeat('a', 50)."\n");

        $run = $this->whenTheSizeIsMeasured('1000');

        self::assertSame("review size: 139 characters against main (code 139, prose 0), at or below the target of 1000\n", $run->getOutput());
    }

    public function testARemovedLineOfCodeCountsLikeAnAddedOne(): void
    {
        $this->history->commitFile('src.php', "keep\ngone\n", 'feat: start');
        $this->main = $this->history->commit('feat: main moves on');
        $this->history->commitFile('src.php', "keep\n", 'feat: build the task');

        $run = $this->whenTheSizeIsMeasured('1000');

        self::assertSame("review size: 115 characters against main (code 115, prose 0), at or below the target of 1000\n", $run->getOutput());
    }

    public function testProseCountsItsChangedWordsAndNotTheUnchangedRestOfTheirLine(): void
    {
        $this->history->commitFile('docs/page.md', "A long unchanged line of prose around one word.\n", 'docs: start');
        $this->main = $this->history->commit('docs: main moves on');
        $this->history->commitFile('docs/page.md', "A long unchanged line of prose around a word.\n", 'docs: build the task');

        $run = $this->whenTheSizeIsMeasured('1000');

        self::assertSame("review size: 178 characters against main (code 0, prose 178), at or below the target of 1000\n", $run->getOutput());
    }

    public function testAMultibyteCharacterCountsOnceAndProseAndCodeAddUpToOneTotal(): void
    {
        $this->history->commitFile('notes.md', "plain\n", 'docs: start');
        $this->main = $this->history->commit('feat: main moves on');
        $this->write('notes.md', "café\n");
        $this->write('src.php', "é\n");
        $multibyte = $this->whenTheSizeIsMeasured('1000');
        $this->write('notes.md', "cafe\n");
        $this->write('src.php', "e\n");
        $ascii = $this->whenTheSizeIsMeasured('1000');

        self::assertSame(0, $multibyte->getExitCode());
        self::assertSame($ascii->getOutput(), $multibyte->getOutput());
        self::assertMatchesRegularExpression('/\(code [1-9]\d*, prose [1-9]\d*\)/', $multibyte->getOutput());
    }

    public function testCommitsOfAnEarlierBuildCountAndALaterMainDoesNot(): void
    {
        $this->history->commitFile('earlier.php', "earlier\n", 'feat: an earlier build');
        $this->history->checkout('main');
        $this->main = $this->history->commitFile('main.php', str_repeat('m', 500)."\n", 'feat: main moves on');
        $this->history->checkout('task');
        $this->write('now.php', "now\n");

        $run = $this->whenTheSizeIsMeasured('1000');

        self::assertSame("review size: 260 characters against main (code 260, prose 0), at or below the target of 1000\n", $run->getOutput());
    }

    public function testWithoutMainsCommitNothingIsMeasured(): void
    {
        $this->main = '';

        $run = $this->whenTheSizeIsMeasured('1000');

        self::assertSame(2, $run->getExitCode());
        self::assertSame("review size: main's commit is not set, so nothing was measured\n", $run->getOutput());
    }

    public function testAMainThatSharesNoCommitWithTheCheckoutMeasuresNothing(): void
    {
        $this->main = str_repeat('0', 40);

        $run = $this->whenTheSizeIsMeasured('1000');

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

    /**
     * @param array{string, string, string} $change
     */
    #[DataProvider('loopCounts')]
    public function testACommittedHeadInABareRepositoryMeasuresAsTheCheckoutHoldingIt(array $change, string $attributes, int $expected): void
    {
        [$path, $before, $after] = $change;
        if ('' !== $attributes) {
            $this->history->commitFile('.gitattributes', $attributes, 'chore: attributes');
        }
        if ('' !== $before) {
            $this->history->commitFile($path, $before, 'feat: start');
        }
        $this->history->push('task');
        $this->main = $this->git('rev-parse', 'task');
        $this->history->commitFile($path, $after, 'feat: build the task');
        $this->history->push('task');

        $checkout = $this->whenTheSizeIsMeasured('120000');
        $head = $this->whenTheHeadIsMeasured('120000', $this->git('rev-parse', 'task'));

        self::assertStringContainsString('review size: '.$expected.' characters', $head->getOutput());
        self::assertSame([$checkout->getExitCode(), $checkout->getOutput()], [$head->getExitCode(), $head->getOutput()]);
    }

    public function testACommittedHeadOneCharacterAboveTheTargetIsAboveIt(): void
    {
        $this->history->commitFile('src.php', str_repeat('a', 119882)."\n", 'feat: build the task');
        $this->history->push('task');

        $run = $this->whenTheHeadIsMeasured('120000', $this->git('rev-parse', 'task'));

        self::assertSame(1, $run->getExitCode());
        self::assertSame("review size: 120001 characters against main (code 120001, prose 0), above the target of 120000\n", $run->getOutput());
    }

    public function testACommittedHeadCountsTheCommitsOfAnEarlierBuildAndNotALaterMain(): void
    {
        $this->history->commitFile('earlier.php', "earlier\n", 'feat: an earlier build');
        $this->history->checkout('main');
        $this->history->commitFile('main.php', str_repeat('m', 500)."\n", 'feat: main moves on');
        $this->history->push('main');
        $this->history->checkout('task');
        $this->history->commitFile('now.php', "now\n", 'feat: this build');
        $this->history->push('task');

        $run = $this->whenTheHeadIsMeasured('1000', $this->git('rev-parse', 'task'));

        self::assertSame("review size: 260 characters against main (code 260, prose 0), at or below the target of 1000\n", $run->getOutput());
    }

    #[TestWith(['--output=x', 'review size: the commit is no object ID, so nothing was measured'])]
    #[TestWith(['HEAD', 'review size: the commit is no object ID, so nothing was measured'])]
    #[TestWith(['0123456789abcdef0123456789abcdef01234567', 'review size: the commit is not in the repository, so nothing was measured'])]
    public function testAHeadThatIsNoCommitOfTheRepositoryMeasuresNothing(string $head, string $line): void
    {
        $run = $this->whenTheHeadIsMeasured('1000', $head);

        self::assertSame([2, $line."\n"], [$run->getExitCode(), $run->getOutput()]);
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

    // In the bare mirror GIT_DIR names, with no checkout, because the hand-back check runs it there.
    private function whenTheHeadIsMeasured(string $target, string $head): Process
    {
        $run = new Process(['/bin/sh', self::SCRIPT, 'size', $target, $head], $this->history->mirror, [...$this->environment(), 'GIT_DIR' => $this->history->mirror], timeout: 20);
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
