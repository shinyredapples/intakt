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
            [$this->root.'/src/*.php', $this->root.'/src/Deep/*.php'],
            $this->patternsFor('src/A.php', 'src/Deep/D.php', 'src/B.php', 'src/Deep/C.php'),
        );
    }

    public function testAFolderWithAFileThatIsNotSelectedKeepsItsSelectedPaths(): void
    {
        $this->write('src/A.php', 'src/B.php', 'src/Ignored.php');

        self::assertSame([$this->root.'/src/A.php', $this->root.'/src/B.php'], $this->patternsFor('src/A.php', 'src/B.php'));
    }

    // Because a pattern never matches these files, and one folded into it would go unchecked.
    public function testASelectedFileThePatternDoesNotMatchKeepsItsPath(): void
    {
        $this->write('src/A.php', 'src/B.php', 'src/.hidden.php', 'src/script');

        self::assertSame(
            [$this->root.'/src/*.php', $this->root.'/src/.hidden.php', $this->root.'/src/script'],
            $this->patternsFor('src/.hidden.php', 'src/A.php', 'src/script', 'src/B.php'),
        );
    }

    // Because the brackets of the folder's name are a character class to glob(), so its pattern finds another folder's files.
    public function testAFolderNamedLikeAPatternKeepsItsPaths(): void
    {
        $this->write('src/[ab]/A.php', 'src/[ab]/B.php', 'src/a/A.php', 'src/a/B.php');

        self::assertSame([$this->root.'/src/[ab]/A.php', $this->root.'/src/[ab]/B.php'], $this->patternsFor('src/[ab]/A.php', 'src/[ab]/B.php'));
    }

    public function testAFolderWithASingleFileKeepsItsPath(): void
    {
        $this->write('src/A.php');

        self::assertSame([$this->root.'/src/A.php'], $this->patternsFor('src/A.php'));
    }

    public function testAMissingFileKeepsItsPath(): void
    {
        $this->write('lib/A.php', 'lib/B.php');

        self::assertSame([$this->root.'/lib/*.php', $this->root.'/lib/Gone.php'], $this->patternsFor('lib/A.php', 'lib/B.php', 'lib/Gone.php'));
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
        return RectorPathPatterns::of(array_values(array_map(fn (string $path): string => $this->root.'/'.$path, $paths)));
    }
}
