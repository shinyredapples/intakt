<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\RectorPathBatches;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\CoversClass;
use Rector\FileSystem\FilePathHelper;
use Rector\Parallel\Command\WorkerCommandLineFactory;
use Rector\ValueObject\Configuration;
use ReflectionClass;

#[CoversClass(RectorPathBatches::class)]
final class RectorPathBatchesTest extends SandboxTestCase
{
    private const string ROOT = '/no/such/root';
    private const int LONGEST_PATH = 4_096;

    public function testAListThatFitsStaysOneBatch(): void
    {
        self::assertSame([['src/A.php', 'src/B.php']], RectorPathBatches::of(self::ROOT, ['src/A.php', 'src/B.php']));
    }

    public function testNoFilesMakeNoBatch(): void
    {
        self::assertSame([], RectorPathBatches::of(self::ROOT, []));
    }

    public function testAListOfExactlyTheLimitIsOneBatchAndOneByteMoreMakesTwo(): void
    {
        $files = $this->filesOfExactly(RectorPathBatches::LONGEST_COMMAND - RectorPathBatches::BYTES_FOR_THE_REST, self::ROOT);

        self::assertSame([$files], RectorPathBatches::of(self::ROOT, $files));

        $files[0] .= 'x';

        self::assertSame([array_slice($files, 0, -1), [array_last($files)]], RectorPathBatches::of(self::ROOT, $files));
    }

    public function testEveryFileIsInExactlyOneBatchAndTheOrderOfTheListDoesNotMatter(): void
    {
        $files = array_map(static fn (int $number): string => 'src/'.str_repeat('a_long_folder/', 20).sprintf('F%04d.php', $number), range(1, 1_000));
        $batches = RectorPathBatches::of(self::ROOT, $files);

        self::assertCount(4, $batches);
        self::assertSame($files, array_merge(...$batches));
        self::assertSame($batches, RectorPathBatches::of(self::ROOT, array_reverse($files)));
    }

    // Because escapeshellarg() turns each quote into four bytes.
    public function testAQuoteInANameCountsAsTheBytesOfItsEscape(): void
    {
        $files = array_map(static fn (int $number): string => str_repeat("'", 100).sprintf('%03d.php', $number), range(1, 300));

        foreach (RectorPathBatches::of(self::ROOT, $files) as $batch) {
            $escaped = implode(' ', array_map(static fn (string $file): string => escapeshellarg(self::ROOT.'/'.$file), $batch));
            self::assertLessThanOrEqual(RectorPathBatches::LONGEST_COMMAND - RectorPathBatches::BYTES_FOR_THE_REST, strlen($escaped) + 1);
        }

        self::assertCount(2, RectorPathBatches::of(self::ROOT, $files));
    }

    // Because Rector's paths start at its working directory, which PHP names without symlinks.
    public function testARootBehindASymlinkCountsWithItsPhysicalLength(): void
    {
        $sandbox = $this->emptySandbox();
        $physical = $sandbox->root.'/'.str_repeat('p', 200);
        mkdir($physical);
        symlink($physical, $sandbox->root.'/l');
        $files = $this->filesOfExactly(RectorPathBatches::LONGEST_COMMAND - RectorPathBatches::BYTES_FOR_THE_REST, (string) realpath($physical));

        self::assertCount(1, RectorPathBatches::of($sandbox->root.'/l', $files));

        $files[0] .= 'x';

        self::assertCount(2, RectorPathBatches::of($sandbox->root.'/l', $files));
    }

    // Because Rector's own factory is what the limit is derived from, a full batch goes through it here with every other path as long as Linux allows one.
    #[BackupGlobals(true)]
    public function testTheLongestWorkerCommandOfAFullBatchStaysBelowTheLimit(): void
    {
        $files = $this->filesOfExactly(RectorPathBatches::LONGEST_COMMAND - RectorPathBatches::BYTES_FOR_THE_REST, self::ROOT);
        $longest = '/'.str_repeat('p', self::LONGEST_PATH - 2);
        $_SERVER['argv'] = ['rector', 'process'];
        $paths = array_map(static fn (string $file): string => self::ROOT.'/'.$file, $files);
        $helper = new ReflectionClass(FilePathHelper::class)->newInstanceWithoutConstructor();

        $configuration = new Configuration(
            isDryRun: true,
            paths: $paths,
        );
        $command = new WorkerCommandLineFactory($helper)->create($longest, 'worker', $configuration, str_repeat('i', 100), 65_535);

        self::assertStringContainsString(escapeshellarg(array_last($paths)), $command);
        // The PHP binary of this run is short and it may have no extension of PHPStan, so those three paths and the configuration's count at their longest here.
        self::assertLessThan(RectorPathBatches::LONGEST_COMMAND - 8 * 1024, strlen($command) + 4 * self::LONGEST_PATH);
    }

    /**
     * @return non-empty-list<string>
     */
    private function filesOfExactly(int $bytes, string $root): array
    {
        $each = 512;

        return array_map(static function (int $number) use ($each, $root): string {
            $name = sprintf('f%04d', $number);

            return $name.str_repeat('x', $each - strlen($root.'/'.$name) - 3);
        }, range(1, intdiv($bytes, $each)));
    }
}
