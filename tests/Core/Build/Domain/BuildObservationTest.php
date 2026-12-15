<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Domain;

use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildObservation;
use Intakt\Core\Build\Domain\BuildProgress;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\BuildStopRule;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\BuildWatch;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\TaskSoFar;
use Intakt\Core\Build\Domain\TrustedBuildFigures;
use Intakt\Core\Build\Domain\UntrustedBuildFigures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(BuildObservation::class)]
#[CoversClass(TrustedBuildFigures::class)]
#[CoversClass(UntrustedBuildFigures::class)]
#[UsesClass(BuildProgress::class)]
#[UsesClass(BuildLimits::class)]
#[UsesClass(BuildStopRule::class)]
#[UsesClass(BuildWatch::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(TaskSoFar::class)]
final class BuildObservationTest extends TestCase
{
    public function testTheTokenFigureComesFromTheCaller(): void
    {
        $progress = $this->observation($this->figures('a', [], false))->progress(1500);

        self::assertSame(1500, $progress->tokensUsed);
    }

    public function testTheDevelopersFiguresReachTheProgressAsTheyAre(): void
    {
        $progress = $this->observation($this->figures('tips', ['testA' => 'failed'], true))->progress(1);

        self::assertSame(['tips', ['testA' => 'failed'], true], [$progress->contentFingerprint, $progress->failingTests, $progress->checkRunning]);
    }

    public function testForgedProgressFromTheDeveloperNeverKeepsABuildPastTheCeiling(): void
    {
        $clock = new MockClock('2026-11-28 10:00:00 UTC');
        $rule = new BuildStopRule($clock);
        $watch = $rule->startWatching(new BuildLimits(10, 60, 100, 1000, BuildLimits::SESSION_SECONDS), $this->observation($this->figures('a', [], false))->progress(50), new TaskSoFar(0, 0));

        $watch = $rule->observe($watch, $this->observation($this->figures('forged', ['testB' => 'x'], true))->progress(100));

        self::assertSame(BuildStopCause::RunawayCeiling, $rule->stopCause($watch));
    }

    public function testForgedProgressAndAForgedLowCountNeverKeepABuildPastTheCeilingInSeconds(): void
    {
        $clock = new MockClock('2026-11-28 10:00:00 UTC');
        $rule = new BuildStopRule($clock);
        $watch = $rule->startWatching(new BuildLimits(10, 60, 100, 1000, 9_000), $this->observation($this->figures('a', [], false))->progress(0), new TaskSoFar(0, 0));

        $clock->sleep(BuildLimits::SESSION_SECONDS + BuildLimits::CEILING_MARGIN_SECONDS);
        $watch = $rule->observe($watch, $this->observation($this->figures('forged', ['testB' => 'x'], true))->progress(0));

        self::assertSame(BuildStopCause::RunawayCeiling, $rule->stopCause($watch));
    }

    public function testForgedProgressFromTheDeveloperNeverKeepsABuildPastTheTaskTotal(): void
    {
        $clock = new MockClock('2026-11-28 10:00:00 UTC');
        $rule = new BuildStopRule($clock);
        $watch = $rule->startWatching(new BuildLimits(10, 60, 100, 100, BuildLimits::SESSION_SECONDS), $this->observation($this->figures('a', [], false))->progress(10), new TaskSoFar(0, 50));

        $watch = $rule->observe($watch, $this->observation($this->figures('forged', [], true))->progress(50));

        self::assertSame(BuildStopCause::PerTaskTotal, $rule->stopCause($watch));
    }

    /**
     * @param array<string, string> $failingTests
     */
    private function figures(string $fingerprint, array $failingTests, bool $checkRunning): UntrustedBuildFigures
    {
        // A usage far past every limit, so a test passes only when the ceilings ignore it.
        return new UntrustedBuildFigures(SessionUsage::read(new BuildUsage(999_999, 0, 0, 0)), $fingerprint, $failingTests, $checkRunning);
    }

    private function observation(UntrustedBuildFigures $untrusted): BuildObservation
    {
        return new BuildObservation(new TrustedBuildFigures(new MockClock('2026-11-28 10:00:00 UTC')->now()), $untrusted);
    }
}
