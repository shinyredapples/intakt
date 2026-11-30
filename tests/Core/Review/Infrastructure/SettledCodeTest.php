<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Memory\Contract\CodeSnapshot;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Infrastructure\CheckedOutFile;
use Intakt\Core\Review\Infrastructure\SettledCode;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettledCode::class)]
#[CoversClass(CheckedOutFile::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(CodeSnapshot::class)]
final class SettledCodeTest extends TestCase
{
    private const int MEGABYTE = 1_048_576;

    private TemporaryRepository $repository;

    // Sparse, so the file takes no disk space, and the memory limit is lowered below its size, so reading it whole would stop the test.
    public function testAFileLargerThanTheMemoryLimitIsHashedTheSameAsHashFile(): void
    {
        $path = $this->repository->path.'/large.bin';
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        ftruncate($handle, 96 * self::MEGABYTE);
        fclose($handle);
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 32 * self::MEGABYTE));

        try {
            $code = new SettledCode()->in(new Checkout($this->repository->path), 'large.bin');
        } finally {
            ini_set('memory_limit', $limit);
        }

        self::assertSame(hash_file('sha256', $path), $code?->hash);
    }

    public function testASmallFileIsHashedAsAWholeFileSnapshot(): void
    {
        file_put_contents($this->repository->path.'/kept.php', "<?php\n");

        $code = new SettledCode()->in(new Checkout($this->repository->path), 'kept.php');

        self::assertEquals(new CodeSnapshot('kept.php', SettledCode::WHOLE_FILE, hash('sha256', "<?php\n")), $code);
    }

    public function testALinkInTheCheckoutIsNotHashed(): void
    {
        file_put_contents($this->repository->path.'/target.php', "<?php\n");
        symlink('target.php', $this->repository->path.'/link.php');

        self::assertNull(new SettledCode()->in(new Checkout($this->repository->path), 'link.php'));
    }

    public function testADeletedFileIsNotHashed(): void
    {
        self::assertNull(new SettledCode()->in(new Checkout($this->repository->path), 'gone.php'));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }
}
