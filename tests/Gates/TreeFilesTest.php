<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GitCall;
use Intakt\Gates\HardenedGitCall;
use Intakt\Gates\Mode;
use Intakt\Gates\ProcessResult;
use Intakt\Gates\ProcessRunner;
use Intakt\Gates\Scope;
use Intakt\Gates\ScopeFailure;
use Intakt\Gates\TreeFiles;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;

#[CoversClass(TreeFiles::class)]
#[UsesClass(Workspace::class)]
#[UsesClass(Scope::class)]
#[UsesClass(ProcessRunner::class)]
#[UsesClass(ProcessResult::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(HardenedGitCall::class)]
final class TreeFilesTest extends SandboxTestCase
{
    public function testAListingEntryGitDoesNotDocumentFails(): void
    {
        self::assertSame("git ls-tree printed an entry it does not document: 100644 blob nothex 5\tREADME.md", $this->listingFailure('100644 blob nothex 5\\tREADME.md\\0', ['README.md']));
    }

    public function testAListingWhoseLastEntryIsCutOffFails(): void
    {
        self::assertSame("git ls-tree printed an entry without its end: 100644 blob 0123abcd 5\tratchet/docs.jso", $this->listingFailure('100644 blob 0123abcd 5\\tratchet/docs.jso', ['ratchet/docs.json']));
    }

    public function testShownFilesOfAnotherLengthThanListedFail(): void
    {
        $sandbox = $this->committedSandbox();
        $workspace = $this->workspace($sandbox);
        $tree = new TreeFiles();
        $entries = $tree->listed($workspace, 'HEAD', ['README.md']);
        self::assertSame(6, $entries['README.md']['size']);
        $entries['README.md']['size'] = 7;

        $this->expectExceptionObject(new ScopeFailure('git show printed 6 bytes for files of 7 bytes'));

        $tree->contents($workspace, $entries);
    }

    // Because only a broken git prints such a listing, a stand-in git prints it for ls-tree and passes every other call on.
    /**
     * @param list<string> $paths
     */
    private function listingFailure(string $printed, array $paths): string
    {
        $sandbox = $this->committedSandbox();
        $tools = $sandbox->root.'-tools';
        $git = new ExecutableFinder()->find('git');
        self::assertNotNull($git);
        new Filesystem()->dumpFile($tools.'/git', "#!/bin/sh\nfor argument in \"\$@\"; do\n  if [ \"\$argument\" = ls-tree ]; then printf '".$printed."'; exit 0; fi\ndone\nexec ".$git." \"\$@\"\n");
        new Filesystem()->chmod($tools.'/git', 0o755);
        $previous = (string) getenv('PATH');
        putenv('PATH='.$tools.':'.$previous);

        try {
            new TreeFiles()->entriesAt($this->workspace($sandbox), 'HEAD', $paths);
        } catch (ScopeFailure $failure) {
            return $failure->getMessage();
        } finally {
            putenv('PATH='.$previous);
            new Filesystem()->remove($tools);
        }

        self::fail('the listing was read');
    }

    private function committedSandbox(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', '# Shop');
        $sandbox->commitAll('chore: start');

        return $sandbox;
    }

    private function workspace(Sandbox $sandbox): Workspace
    {
        return new Workspace($sandbox->root, dirname(__DIR__, 2), Mode::Full, null);
    }
}
