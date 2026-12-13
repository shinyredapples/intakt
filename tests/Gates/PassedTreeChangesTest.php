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
final class PassedTreeChangesTest extends PassedTreeTestCase
{
    /**
     * @param Closure(Sandbox): mixed          $prepare
     * @param Closure(Sandbox, Sandbox): mixed $change
     */
    #[DataProvider('changesAfterAPass')]
    public function testAChangeAfterThePassRunsTheCheckAgain(Closure $prepare, Closure $change): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $prepare($root);
        $this->pass($root, $home);

        $change($root, $home);

        self::assertFalse($this->tree($root, $home)->hasPassed());
    }

    /**
     * @return iterable<string, array{Closure(Sandbox): mixed, Closure(Sandbox, Sandbox): mixed}>
     */
    public static function changesAfterAPass(): iterable
    {
        $nothing = static fn (Sandbox $root): null => null;

        yield 'an edited tracked file' => [$nothing, static fn (Sandbox $root, Sandbox $home) => $root->write('README.md', "edited\n")];
        yield 'a new untracked file' => [$nothing, static fn (Sandbox $root, Sandbox $home) => $root->write('notes.txt', "new\n")];
        yield 'a file only .git/info/exclude leaves out' => [static fn (Sandbox $root) => $root->write('.git/info/exclude', "notes.md\n"), static fn (Sandbox $root, Sandbox $home) => $root->write('notes.md', "new\n")];

        foreach (['vendor/autoload.php', '.env.test.local', 'phpunit.xml'] as $ignored) {
            yield 'the ignored '.$ignored => [
                static function (Sandbox $root) use ($ignored): void {
                    $root->write('.gitignore', "/var/\n/.env.*.local\n/vendor/\n/phpunit.xml\n");
                    $root->write($ignored, "<?php\n");
                    $root->commitAll('chore: ignore the installed files');
                },
                static fn (Sandbox $root, Sandbox $home) => $root->write($ignored, "<?php // edited\n"),
            ];
        }

        // Because the gates list these, they count although the check writes under the same names.
        foreach (['var/tracked.md', '.phpunit.cache/notes.md', 'config/reference.php', 'config/schema.json'] as $tracked) {
            yield 'the tracked '.$tracked => [static fn (Sandbox $root) => self::track($root, $tracked), static fn (Sandbox $root, Sandbox $home) => $root->write($tracked, "edited\n")];
        }

        // Because the ignored gate judges a tracked file by the rules above it, whether git ignores the rule file or the tracked file is gone.
        foreach (['there' => false, 'gone' => true] as $state => $gone) {
            yield 'an ignored rule file above a tracked file that is '.$state => [
                static function (Sandbox $root) use ($gone): void {
                    self::track($root, 'var/notes/example.md');
                    $root->write('var/.gitignore', "# none\n");
                    if ($gone) {
                        unlink($root->root.'/var/notes/example.md');
                    }
                },
                static fn (Sandbox $root, Sandbox $home) => $root->write('var/.gitignore', "example.md\n"),
            ];
        }

        yield 'an untracked file under a var/ that is not ignored' => [self::leaveVarIn(...), static fn (Sandbox $root, Sandbox $home) => $root->write('var/notes.md', "edited\n")];

        // Because the gates run from the home: its tools, their configuration, the ratchet list phpstan includes and the classes its autoloader finds.
        foreach (['bin/check', 'composer.lock', 'config/gates/src/Gate.php', 'migrations/Version1.php', 'ratchet/provider-literals.neon', 'src/Kernel.php', 'tests/Support/Project.php', 'vendor/bin/phpunit'] as $input) {
            yield 'the '.$input.' of the home' => [$nothing, static fn (Sandbox $root, Sandbox $home) => $home->write($input, "changed\n")];
        }

        yield 'a new commit with the same tree' => [$nothing, static fn (Sandbox $root, Sandbox $home) => $root->git('commit', '--quiet', '--allow-empty', '--message', 'chore: same tree')];
        yield 'a history made shallow' => [$nothing, static fn (Sandbox $root, Sandbox $home) => self::makeShallow($root)];
        yield 'a deepened shallow history' => [self::makeShallow(...), static fn (Sandbox $root, Sandbox $home) => unlink($root->root.'/.git/shallow')];
    }

    /**
     * @param Closure(Sandbox, Sandbox): mixed $link
     */
    #[DataProvider('linksOutOfTheTree')]
    public function testAnEditedFileBehindALinkRunsTheCheckAgain(Closure $link): void
    {
        [$root, $home] = $this->checkedTreeAndHome();
        $elsewhere = $this->emptySandbox();
        $elsewhere->write('guide.md', "clean\n");
        $link($root, $elsewhere);
        $this->pass($root, $home);

        $elsewhere->write('guide.md', "edited\n");

        self::assertFalse($this->tree($root, $home)->hasPassed());
    }

    /**
     * @return iterable<string, array{Closure(Sandbox, Sandbox): mixed}>
     */
    public static function linksOutOfTheTree(): iterable
    {
        yield 'a linked folder' => [static fn (Sandbox $root, Sandbox $elsewhere) => $root->symlink('vendor', $elsewhere->root)];
        yield 'a linked file' => [static fn (Sandbox $root, Sandbox $elsewhere) => $root->symlink('guide.md', $elsewhere->root.'/guide.md')];
        yield 'a tracked file whose folder became a link' => [static function (Sandbox $root, Sandbox $elsewhere): void {
            self::track($root, 'docs/guide.md');
            unlink($root->root.'/docs/guide.md');
            rmdir($root->root.'/docs');
            $root->symlink('docs', $elsewhere->root);
        }];
    }
}
