<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GatesCache;
use Intakt\Gates\RectorPathBatches;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Rector\FileSystem\FilePathHelper;
use Rector\Parallel\Command\WorkerCommandLineFactory;
use Rector\ValueObject\Configuration;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;

#[CoversClass(RectorPathBatches::class)]
#[UsesClass(GatesCache::class)]
final class RectorPathBatchesTest extends SandboxTestCase
{
    private const string ROOT = '/no/such/root';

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

        self::assertCount(7, $batches);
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

        self::assertCount(3, RectorPathBatches::of(self::ROOT, $files));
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

    // Because Rector's own factory is what the limit is derived from, a full batch goes through it here with every other path as long as Linux allows one and made of quotes, which escaping makes four bytes each.
    #[BackupGlobals(true)]
    public function testTheLongestWorkerCommandOfAFullBatchStaysBelowTheLimit(): void
    {
        $files = $this->filesOfExactly(RectorPathBatches::LONGEST_COMMAND - RectorPathBatches::BYTES_FOR_THE_REST, self::ROOT);
        $quotes = str_repeat("'", RectorPathBatches::LONGEST_PATH - 1);
        $_SERVER['argv'] = ['rector', 'process', '--config='.$quotes];
        $paths = array_map(static fn (string $file): string => self::ROOT.'/'.$file, $files);
        $helper = new ReflectionClass(FilePathHelper::class);
        $filesystem = $helper->getConstructor()?->getParameters()[0]->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $filesystem);
        $filesystemClass = $filesystem->getName();

        $configuration = new Configuration(
            isDryRun: true,
            paths: $paths,
        );
        $command = new WorkerCommandLineFactory($helper->newInstance(new $filesystemClass()))->create($quotes, 'worker', $configuration, str_repeat('i', 100), 65_535);

        self::assertStringContainsString(escapeshellarg(array_last($paths)), $command);
        self::assertStringContainsString(escapeshellarg($quotes), $command);
        // The PHP binary of this run is short and it may have no extension of PHPStan, so those three paths count at their longest escaped length here.
        self::assertLessThanOrEqual(RectorPathBatches::LONGEST_COMMAND, strlen($command) + 1 + 3 * RectorPathBatches::LONGEST_ESCAPED_PATH);
    }

    // Because PHPStan's extension comes twice, the second time inside a quoted ini setting, an extension path of quotes must fit the bytes kept for each path.
    public function testAnExtensionPathOfQuotesFitsItsShareOfTheRest(): void
    {
        $path = str_repeat("'", RectorPathBatches::LONGEST_PATH - 1);

        self::assertLessThanOrEqual(RectorPathBatches::LONGEST_ESCAPED_PATH, strlen(' '.escapeshellarg("phpstan.turboExtensionPath='".$path."'")));
    }

    /**
     * @return non-empty-list<string>
     */
    public function testAChangedConfigurationPicksADifferentCacheFolder(): void
    {
        $configuration = $this->emptySandbox();
        $configuration->write('rector.php', '<?php');
        $before = RectorPathBatches::cacheDirectory($configuration->root.'/rector.php');

        $configuration->write('rector.php', "<?php\n");

        self::assertStringStartsWith(GatesCache::directory().'/rector/', $before);
        self::assertNotSame($before, RectorPathBatches::cacheDirectory($configuration->root.'/rector.php'));
    }

    public function testAnUnreadableConfigurationFailsInsteadOfNamingAFolder(): void
    {
        $this->expectException(RuntimeException::class);

        RectorPathBatches::cacheDirectory('/no/such/rector.php');
    }

    private function filesOfExactly(int $bytes, string $root): array
    {
        $each = 512;
        $count = intdiv($bytes, $each);

        // The last file also takes the bytes that do not fill a whole one, so the list is exactly $bytes long.
        return array_map(static function (int $number) use ($each, $root, $count, $bytes): string {
            $name = sprintf('f%04d', $number);
            $length = $each + ($number === $count ? $bytes % $each : 0);

            return $name.str_repeat('x', $length - strlen($root.'/'.$name) - 3);
        }, range(1, $count));
    }
}
