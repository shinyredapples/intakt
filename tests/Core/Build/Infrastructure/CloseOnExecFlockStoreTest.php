<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Infrastructure;

use Intakt\Core\Build\Infrastructure\CloseOnExecFlockStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Process\Process;

#[CoversClass(CloseOnExecFlockStore::class)]
final class CloseOnExecFlockStoreTest extends TestCase
{
    private string $directory;

    public function testALockIsHeldByOneOwnerUntilItIsReleased(): void
    {
        $held = $this->lock('a head');
        $other = $this->lock('a head');

        self::assertSame([true, true, false], [$held->acquire(), $held->acquire(), $other->acquire()]);
        $held->release();

        self::assertSame([false, true], [$held->isAcquired(), $other->acquire()]);
    }

    public function testLocksOfTwoNamesDoNotBlockEachOther(): void
    {
        $one = $this->lock('../a/head');
        $two = $this->lock('../a-head');

        self::assertSame([true, true], [$one->acquire(), $two->acquire()]);
    }

    public function testACommandStartedUnderTheLockDoesNotKeepIt(): void
    {
        $held = $this->lock('a head');
        self::assertTrue($held->acquire());
        $command = new Process([PHP_BINARY, '-r', 'echo "started"; fflush(STDOUT); sleep(60);']);
        $command->start();
        $command->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'started'));
        $held->release();

        try {
            $taken = $this->lock('a head')->acquire();
            $running = $command->isRunning();
        } finally {
            $command->stop(0);
        }

        self::assertSame([true, true], [$running, $taken]);
    }

    public function testADirectoryThatCannotBeMadeFailsInsteadOfPassingForAHeldLock(): void
    {
        new Filesystem()->dumpFile($this->directory, 'a file');

        $this->expectException(LockAcquiringException::class);

        $this->lock('a head')->acquire();
    }

    public function testALockFileThatCannotBeOpenedFailsInsteadOfPassingForAHeldLock(): void
    {
        new Filesystem()->mkdir($this->directory.'/'.hash('sha256', 'a head').'.lock');

        $this->expectException(LockAcquiringException::class);

        $this->lock('a head')->acquire();
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-close-on-exec-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private function lock(string $name): LockInterface
    {
        return new LockFactory(new CloseOnExecFlockStore($this->directory))->createLock($name, ttl: null);
    }
}
