<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Domain;

use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildLimitsRefused;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildLimits::class)]
#[CoversClass(BuildLimitsRefused::class)]
final class BuildLimitsTest extends TestCase
{
    /**
     * @return iterable<string, array{list<int>}>
     */
    public static function limitsWithANonPositiveValue(): iterable
    {
        yield 'allowance' => [[0, 600, 4_000, 10_000, 9_000]];
        yield 'idle limit' => [[1_000, 0, 4_000, 10_000, 9_000]];
        yield 'ceiling' => [[1_000, 600, -1, 10_000, 9_000]];
        yield 'per-task total' => [[1_000, 600, 4_000, 0, 9_000]];
        yield 'per-task total of seconds' => [[1_000, 600, 4_000, 10_000, 0]];
        yield 'ceiling of seconds' => [[1_000, 600, 4_000, 10_000, 9_000, 0]];
    }

    /**
     * @param list<int> $limits
     */
    #[DataProvider('limitsWithANonPositiveValue')]
    public function testLimitsWithAValueBelowOneAreRefused(array $limits): void
    {
        $this->expectException(BuildLimitsRefused::class);

        new BuildLimits(...$limits);
    }

    public function testLimitsWithACeilingBelowTheAllowanceAreRefused(): void
    {
        $this->expectException(BuildLimitsRefused::class);

        new BuildLimits(1_000, 600, 999, 10_000, 9_000);
    }

    public function testAPerTaskTotalOfSecondsBelowTheSessionAllowanceIsRefused(): void
    {
        $this->expectException(BuildLimitsRefused::class);
        $this->expectExceptionMessageIs('The per-task total of 2999 seconds is below the session allowance of 3000 seconds.');

        new BuildLimits(1_000, 600, 4_000, 10_000, BuildLimits::SESSION_SECONDS - 1);
    }

    public function testLimitsOfOneEachAndTotalsEqualToTheirFloorsAreAccepted(): void
    {
        $limits = new BuildLimits(1, 1, 1, 1, BuildLimits::SESSION_SECONDS);

        self::assertSame([1, BuildLimits::SESSION_SECONDS, BuildLimits::SESSION_SECONDS + BuildLimits::CEILING_MARGIN_SECONDS], [$limits->ceilingTokens, $limits->taskTotalSeconds, $limits->ceilingSeconds]);
    }
}
