<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\ClosedBuildStarts;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Build\UseCase\BuildTask\RunLockedBuildStarts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;

// Two factories on one lock directory, because each opens its own lock file, as a worker's and the deploy's processes do.
#[CoversClass(RunLockedBuildStarts::class)]
#[CoversClass(ClosedBuildStarts::class)]
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(BuildClaimedTaskHandler::class)]
final class RunLockedBuildStartsTest extends TestCase
{
    private string $directory;

    private LockFactory $worker;

    private RunLockedBuildStarts $starts;

    public function testABuildWhoseRunLockAWorkerHoldsCountsAsRunning(): void
    {
        $build = $this->workerRuns($this->claim(7));

        $closed = $this->starts->closeIdle([$this->claim(7)]);

        self::assertSame(1, $closed->running);
        $build->release();
    }

    public function testAClaimWhoseBuildDoesNotRunCountsAsIdleAndItsBuildCannotStartUntilTheRelease(): void
    {
        $closed = $this->starts->closeIdle([$this->claim(7)]);
        self::assertSame(0, $closed->running);
        self::assertFalse($this->workerStarts($this->claim(7)));

        $closed->release();

        self::assertTrue($this->workerStarts($this->claim(7)));
    }

    public function testTwoClaimsOfOneTaskTakeItsRunLockOnce(): void
    {
        $closed = $this->starts->closeIdle([$this->claim(7, 1), $this->claim(7, 2), $this->claim(8)]);

        self::assertSame(0, $closed->running);
        self::assertFalse($this->workerStarts($this->claim(8)));
        $closed->release();
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-build-starts-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
        $this->worker = new LockFactory(new FlockStore($this->directory));
        $this->starts = new RunLockedBuildStarts(new LockFactory(new FlockStore($this->directory)));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private function claim(int $issue, int $slot = 1): BuildClaimedTask
    {
        return new BuildClaimedTask('alpha', $issue, $slot, new DateTimeImmutable('2026-12-12 07:00:00'));
    }

    private function workerRuns(BuildClaimedTask $claimed): LockInterface
    {
        $lock = $this->worker->createLock(BuildClaimedTaskHandler::runLockKeyOf($claimed), ttl: null);
        self::assertTrue($lock->acquire(blocking: false));

        return $lock;
    }

    private function workerStarts(BuildClaimedTask $claimed): bool
    {
        $lock = $this->worker->createLock(BuildClaimedTaskHandler::runLockKeyOf($claimed), ttl: null);
        $started = $lock->acquire(blocking: false);
        $lock->release();

        return $started;
    }
}
