<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\UseCase\BuildTask\ClaimRunLock;
use Intakt\Core\Lanes\Contract\SlotClaim;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

// On the flock store the install uses, because a probe and a build hold separate handles on one file, as two processes do.
#[CoversClass(ClaimRunLock::class)]
#[UsesClass(SlotClaim::class)]
final class ClaimRunLockTest extends TestCase
{
    private string $directory;

    public function testAClaimCountsAsRunningOnlyWhileItsBuildRuns(): void
    {
        $claim = $this->claim('alpha', 7, 1);

        $during = $this->lock()->whileRunning($claim, fn (): bool => $this->lock()->isRunning($claim));

        self::assertTrue($during);
        self::assertFalse($this->lock()->isRunning($claim));
    }

    public function testALaterClaimOfTheSameTaskInTheSameSlotIsNotRunningWhileTheEarlierOneRuns(): void
    {
        $earlier = $this->claim('alpha', 7, 1);
        $later = new SlotClaim('alpha', 7, 1, $earlier->claimedAt->modify('+1 microsecond'));

        $laterRunning = $this->lock()->whileRunning($earlier, fn (): bool => $this->lock()->isRunning($later));

        self::assertFalse($laterRunning);
    }

    public function testAClaimOfAnotherProjectWhoseNameRunsIntoTheTaskNumberIsNotRunning(): void
    {
        $running = $this->claim('alpha1', 2, 3);
        $other = $this->claim('alpha', 12, 3);

        self::assertFalse($this->lock()->whileRunning($running, fn (): bool => $this->lock()->isRunning($other)));
    }

    public function testAProbeLeavesTheMarkerFreeForTheBuildThatStartsAfterIt(): void
    {
        $claim = $this->claim('alpha', 7, 1);
        self::assertFalse($this->lock()->isRunning($claim));

        self::assertSame('built', $this->lock()->whileRunning($claim, static fn (): string => 'built'));
    }

    public function testABuildThatThrowsGivesItsMarkerBack(): void
    {
        $claim = $this->claim('alpha', 7, 1);
        $thrown = null;

        try {
            $this->lock()->whileRunning($claim, static fn (): string => 7 === $claim->task ? throw new RuntimeException('the job failed') : 'built');
        } catch (RuntimeException $failure) {
            $thrown = $failure;
        }

        self::assertNotNull($thrown);
        self::assertFalse($this->lock()->isRunning($claim));
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-claim-run-lock-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private function claim(string $project, int $task, int $slot): SlotClaim
    {
        return new SlotClaim($project, $task, $slot, new DateTimeImmutable('2026-12-15T10:00:00.123456Z'));
    }

    // A new factory per call, so the probe never shares a lock object with the build it probes.
    private function lock(): ClaimRunLock
    {
        return new ClaimRunLock(new LockFactory(new FlockStore($this->directory)));
    }
}
