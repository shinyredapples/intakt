<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\CloneAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// Real files and a real process, because what ends the access of a dead worker is the kernel.
#[CoversClass(CloneAccess::class)]
final class CloneAccessTest extends TestCase
{
    private const int SIGKILL = 9;

    private string $clone;

    private ?int $child = null;

    public function testACloneIsReadableOnlyWhileItsRunLasts(): void
    {
        $access = new CloneAccess();
        self::assertFalse($access->isGranted($this->clone));

        $during = $access->whileGranted($this->clone, fn (): array => [$access->isGranted($this->clone), $access->isGranted($this->clone)]);

        self::assertSame([true, true], $during);
        self::assertFalse($access->isGranted($this->clone));
        self::assertDirectoryExists($this->clone);
        self::assertFileDoesNotExist($this->clone.'.lock');
    }

    public function testARunThatFailsEndsTheAccessToo(): void
    {
        $access = new CloneAccess();

        try {
            $access->whileGranted($this->clone, static fn (): never => throw new RuntimeException('the review failed'));
        } catch (RuntimeException $failed) {
            self::assertSame('the review failed', $failed->getMessage());
        }

        self::assertFalse($access->isGranted($this->clone));
    }

    public function testAKilledWorkerEndsTheAccessWhileItsReviewerStillRunsAndItsCloneIsLeft(): void
    {
        $worker = new Process([PHP_BINARY, __DIR__.'/Fixtures/clone-access-worker.php', $this->clone], timeout: 60);
        $worker->start();
        // Up to the end of the line and checked, because process 0 in a signal means the test's own group.
        $worker->waitUntil(static fn (): bool => str_contains($worker->getOutput(), "\n"));
        self::assertMatchesRegularExpression('/\Achild [1-9]\d*\n\z/', $worker->getOutput(), $worker->getErrorOutput());
        $this->child = (int) substr($worker->getOutput(), strlen('child '));
        self::assertTrue(new CloneAccess()->isGranted($this->clone));

        $worker->signal(self::SIGKILL);
        $worker->wait();

        self::assertTrue(posix_kill($this->child, 0), 'The reviewer the worker started ended with it, so nothing could have inherited the lock.');
        self::assertFileExists($this->clone.'.lock');
        self::assertFalse(new CloneAccess()->isGranted($this->clone));
    }

    public function testAnAccessThatCannotBeGrantedStartsNoRun(): void
    {
        $this->expectException(IOException::class);

        new CloneAccess()->whileGranted($this->clone.'/missing/clone', static fn (): never => self::fail('The run started without its access.'));
    }

    protected function setUp(): void
    {
        $this->clone = sys_get_temp_dir().'/intakt-clone-access-'.bin2hex(random_bytes(8)).'/landed';
        new Filesystem()->mkdir($this->clone);
    }

    protected function tearDown(): void
    {
        if (null !== $this->child) {
            posix_kill($this->child, self::SIGKILL);
        }
        new Filesystem()->remove(dirname($this->clone));
    }
}
