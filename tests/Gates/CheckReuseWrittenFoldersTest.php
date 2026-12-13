<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CheckCommand;
use Intakt\Gates\FoldersOnce;
use Intakt\Gates\FullReport;
use Intakt\Gates\JsonNode;
use Intakt\Gates\Options;
use Intakt\Gates\PassedTree;
use Intakt\Gates\RawResult;
use Intakt\Gates\TreeFingerprint;
use Intakt\Gates\TreeWalk;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(CheckCommand::class)]
#[CoversClass(Options::class)]
#[UsesClass(FoldersOnce::class)]
#[UsesClass(PassedTree::class)]
#[UsesClass(RawResult::class)]
#[UsesClass(TreeFingerprint::class)]
#[UsesClass(TreeWalk::class)]
#[UsesClass(JsonNode::class)]
final class CheckReuseWrittenFoldersTest extends CheckReuseTestCase
{
    #[DataProvider('gateInputsWhereTheCheckWrites')]
    public function testAnEditedGateInputWhereTheCheckWritesFailsAsAFreshRunWould(string $ignored, string $path, bool $tracked): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "clean\n");
        $sandbox->write('.gitignore', $ignored);
        // Because the folders above a counted path under var/ count too, the run that first creates the check's folder notes nothing.
        mkdir($sandbox->root.'/'.FullReport::FOLDER, 0o777, true);
        if ($tracked) {
            $sandbox->write($path, "clean\n");
            $sandbox->git('add', '--force', $path);
        }
        $sandbox->commitAll('feat: start');
        $this->waitForTheNextSecond();
        $first = $this->check($sandbox);
        $recorded = is_file($sandbox->root.'/.git/'.PassedTree::RECORD);
        $sandbox->write($path, "a long dash \u{2014} here\n");

        $reused = $this->check($sandbox, '--reuse');
        $fresh = $this->check($sandbox);

        self::assertTrue($first->passed('dashes'), $first->output());
        self::assertSame($tracked, $recorded, 'Only a tree that ignores the folder of the check keeps a record.');
        self::assertSame([1, 1], [$reused->exitCode(), $fresh->exitCode()], $reused->output());
        self::assertTrue($reused->failed('dashes'), $reused->output());
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function gateInputsWhereTheCheckWrites(): iterable
    {
        yield 'a tracked file under an ignored var/' => ["/var/\n", 'var/tracked.md', true];
        yield 'an untracked file under a var/ that is not ignored' => ['', 'var/notes.md', false];
        yield 'a tracked file under an ignored .phpunit.cache/' => ["/var/\n/.phpunit.cache/\n", '.phpunit.cache/notes.md', true];
        yield 'a tracked config/reference.php' => ["/var/\n/config/reference.php\n", 'config/reference.php', true];
    }

    public function testAnEditedFileUnderAnIgnoredVarStillReusesThePass(): void
    {
        $sandbox = $this->committedSandbox("clean\n");
        $this->check($sandbox);
        $sandbox->write('var/cache/notes.md', "a long dash \u{2014} here\n");

        $reused = $this->check($sandbox, '--reuse');
        $fresh = $this->check($sandbox);

        self::assertSame([self::REUSED], $reused->lines(), $reused->output());
        self::assertSame(0, $fresh->exitCode(), $fresh->output());
    }

    // Because the run that creates var/ changes the folder it checks, it notes nothing; the next run of the unchanged tree does.
    public function testTheCheckThatCreatesTheVarFolderNotesNoPassAndTheNextOneDoes(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "clean\n");
        $sandbox->write('.gitignore', "/var/\n");
        $sandbox->commitAll('feat: start');
        $this->waitForTheNextSecond();

        $this->check($sandbox);
        $afterTheFirst = is_file($sandbox->root.'/.git/'.PassedTree::RECORD);
        $this->waitForTheNextSecond();
        $this->check($sandbox);

        self::assertFalse($afterTheFirst);
        self::assertFileExists($sandbox->root.'/.git/'.PassedTree::RECORD);
    }
}
