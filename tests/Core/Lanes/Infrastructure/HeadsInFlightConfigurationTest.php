<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Infrastructure\HeadsInFlightConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

#[CoversClass(HeadsInFlightConfiguration::class)]
final class HeadsInFlightConfigurationTest extends TestCase
{
    public function testAWrittenLimitIsTheLimitOfItsProject(): void
    {
        self::assertSame(['alpha' => 4], HeadsInFlightConfiguration::limitsOf(['alpha'], ['alpha' => 4]));
    }

    public function testAProjectWithoutALimitIsLeftToTheBuildSlots(): void
    {
        self::assertSame(['alpha' => 4, 'beta' => null], HeadsInFlightConfiguration::limitsOf(['alpha', 'beta'], ['alpha' => 4]));
    }

    public function testZeroTurnsTheLimitOffAndIsAccepted(): void
    {
        self::assertSame(['alpha' => 0], HeadsInFlightConfiguration::limitsOf(['alpha'], ['alpha' => 0]));
    }

    public function testAnExplicitNullStopsTheBootInsteadOfTakingTheBuildSlots(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        HeadsInFlightConfiguration::limitsOf(['alpha', 'beta'], ['beta' => null]);
    }

    public function testProjectsNamedWithDigitsKeepTheirLimits(): void
    {
        self::assertSame([0 => 3, 7 => null], HeadsInFlightConfiguration::limitsOf([0, 7], [0 => 3]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refusedLimits(): iterable
    {
        yield 'below zero' => [-1];
        yield 'a fraction' => [2.5];
        yield 'text' => ['4'];
        yield 'a boolean' => [true];
        yield 'nothing' => [null];
    }

    #[DataProvider('refusedLimits')]
    public function testALimitThatIsNoWholeNumberOfZeroOrMoreStopsTheBoot(mixed $limit): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches('/\(heads_in_flight\) must be a whole number of 0 or more/');

        HeadsInFlightConfiguration::limitsOf(['alpha'], ['alpha' => $limit]);
    }
}
