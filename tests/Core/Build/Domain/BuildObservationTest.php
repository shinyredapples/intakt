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
final class BuildObservationTest extends TestCase
{
    public function testBothTokenFiguresComeFromTheCaller(): void
    {
        $progress = $this->observation($this->figures('a', [], false, 999_999))->progress(1500, 2500);

        self::assertSame([1500, 2500], [$progress->tokensUsed, $progress->taskTokensUsed]);
    }

    public function testTheBuildersFiguresReachTheProgressAsTheyAre(): void
    {
        $progress = $this->observation($this->figures('tips', ['testA' => 'failed'], true))->progress(1, 1);

        self::assertSame(['tips', ['testA' => 'failed'], true], [$progress->contentFingerprint, $progress->failingTests, $progress->checkRunning]);
    }

    public function testForgedProgressFromTheBuilderNeverKeepsABuildPastTheCeiling(): void
    {
        $clock = new MockClock('2026-11-28 10:00:00 UTC');
        $rule = new BuildStopRule($clock);
        $watch = $rule->startWatching(new BuildLimits(10, 60, 100, 1000), $this->observation($this->figures('a', [], false, 0))->progress(50, 50));

        $watch = $rule->observe($watch, $this->observation($this->figures('forged', ['testB' => 'x'], true, 0))->progress(100, 100));

        self::assertSame(BuildStopCause::RunawayCeiling, $rule->stopCause($watch));
    }

    public function testForgedProgressFromTheBuilderNeverKeepsABuildPastTheTaskTotal(): void
    {
        $clock = new MockClock('2026-11-28 10:00:00 UTC');
        $rule = new BuildStopRule($clock);
        $watch = $rule->startWatching(new BuildLimits(10, 60, 100, 100), $this->observation($this->figures('a', [], false, 0))->progress(50, 50));

        $watch = $rule->observe($watch, $this->observation($this->figures('forged', [], true, 0))->progress(100, 100));

        self::assertSame(BuildStopCause::PerTaskTotal, $rule->stopCause($watch));
    }

    private function observation(UntrustedBuildFigures $untrusted): BuildObservation
    {
        return new BuildObservation(new TrustedBuildFigures(new MockClock('2026-11-28 10:00:00 UTC')->now()), $untrusted);
    }

    /**
     * @param array<string, string> $failingTests
     */
    private function figures(string $fingerprint, array $failingTests, bool $checkRunning, int $reportedTokens = 0): UntrustedBuildFigures
    {
        return new UntrustedBuildFigures(SessionUsage::read(new BuildUsage($reportedTokens, 0, 0, 0)), $fingerprint, $failingTests, $checkRunning);
    }
}
