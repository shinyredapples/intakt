<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\RectorPathPatterns;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(RectorPathPatterns::class)]
final class RectorPathPatternsTest extends TestCase
{
    private string $root;

    public function testAFolderWhoseEveryPhpFileIsSelectedBecomesOnePattern(): void
    {
        $this->write('src/A.php', 'src/B.php', 'src/Deep/C.php', 'src/Deep/D.php');

        self::assertSame(
            ['src/*.php', 'src/Deep/*.php'],
            $this->patternsFor('src/A.php', 'src/Deep/D.php', 'src/B.php', 'src/Deep/C.php'),
        );
    }

    public function testAFolderWithAFileThatIsNotSelectedKeepsItsSelectedPaths(): void
    {
        $this->write('src/A.php', 'src/B.php', 'src/Ignored.php');

        self::assertSame(['src/A.php', 'src/B.php'], $this->patternsFor('src/A.php', 'src/B.php'));
    }

    // Because a pattern never matches these files, and one folded into it would go unchecked.
    public function testASelectedFileThePatternDoesNotMatchKeepsItsPath(): void
    {
        $this->write('src/A.php', 'src/B.php', 'src/.hidden.php', 'src/script');

        self::assertSame(
            ['src/*.php', 'src/.hidden.php', 'src/script'],
            $this->patternsFor('src/.hidden.php', 'src/A.php', 'src/script', 'src/B.php'),
        );
    }

    // Because the brackets of the folder's name are a character class to glob(), so its pattern finds another folder's files.
    public function testAFolderNamedLikeAPatternKeepsItsPaths(): void
    {
        $this->write('src/[ab]/A.php', 'src/[ab]/B.php', 'src/a/A.php', 'src/a/B.php');

        self::assertSame(['src/[ab]/A.php', 'src/[ab]/B.php'], $this->patternsFor('src/[ab]/A.php', 'src/[ab]/B.php'));
    }

    public function testAFolderWithASingleFileKeepsItsPath(): void
    {
        $this->write('src/A.php');

        self::assertSame(['src/A.php'], $this->patternsFor('src/A.php'));
    }

    public function testAMissingFileKeepsItsPath(): void
    {
        $this->write('src/A.php', 'src/B.php');

        self::assertSame(['src/*.php', 'src/Gone.php'], $this->patternsFor('src/A.php', 'src/B.php', 'src/Gone.php'));
    }

    public function testTheFilesDirectlyUnderTheRootBecomeOnePattern(): void
    {
        $this->write('A.php', 'B.php');

        self::assertSame(['*.php'], $this->patternsFor('A.php', 'B.php'));
    }

    // Because Rector checks every file under a folder its pattern matches, also under one named like a selected PHP file.
    public function testAFolderThatHoldsAFolderNamedLikeAPhpFileKeepsItsPaths(): void
    {
        $this->write('src/A.php', 'src/B.php', 'src/C.php/Inside.php');

        self::assertSame(['src/A.php', 'src/B.php', 'src/C.php'], $this->patternsFor('src/A.php', 'src/B.php', 'src/C.php'));
    }

    // Because Rector runs in the physical folder, the name of a root behind a symlink says nothing about what its patterns match there.
    public function testARootBehindASymlinkIsReadInItsPhysicalFolder(): void
    {
        $this->write('root[ab]/src/A.php', 'root[ab]/src/B.php');
        symlink($this->root.'/root[ab]', $this->root.'/link');

        self::assertSame(['src/A.php', 'src/B.php'], RectorPathPatterns::of($this->root.'/link', ['src/A.php', 'src/B.php'])->paths);
    }

    public function testAnUnchangedSelectionReportsNothing(): void
    {
        $this->write('src/A.php', 'src/B.php', 'lib/C.php');

        self::assertSame([], RectorPathPatterns::of($this->root, ['src/A.php', 'src/B.php', 'lib/C.php'])->changed());
    }

    public function testASingleFileThatDisappearsIsReported(): void
    {
        $this->write('lib/C.php');
        $patterns = RectorPathPatterns::of($this->root, ['lib/C.php']);
        unlink($this->root.'/lib/C.php');

        self::assertSame(['lib/C.php'], $patterns->changed());
    }

    public function testAFileOfAFoldedFolderThatBecomesAFolderIsReported(): void
    {
        $this->write('src/A.php', 'src/B.php');
        $patterns = RectorPathPatterns::of($this->root, ['src/A.php', 'src/B.php']);
        unlink($this->root.'/src/B.php');
        mkdir($this->root.'/src/B.php');

        self::assertSame(['src/B.php'], $patterns->changed());
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/rector-path-patterns-test-'.getmypid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function write(string ...$paths): void
    {
        foreach ($paths as $path) {
            new Filesystem()->dumpFile($this->root.'/'.$path, "<?php\n");
        }
    }

    /**
     * @return list<string>
     */
    private function patternsFor(string ...$paths): array
    {
        return RectorPathPatterns::of($this->root, array_values($paths))->paths;
    }
}
