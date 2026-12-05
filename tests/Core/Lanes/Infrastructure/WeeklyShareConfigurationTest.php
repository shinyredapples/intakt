<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Infrastructure\WeeklyShareConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

#[CoversClass(WeeklyShareConfiguration::class)]
final class WeeklyShareConfigurationTest extends TestCase
{
    public function testAWrittenShareIsTheShareOfItsProject(): void
    {
        self::assertSame(['alpha' => 40], WeeklyShareConfiguration::sharesOf(['alpha'], ['alpha' => 40]));
    }

    public function testAProjectWithoutAShareGetsTheWholeWeight(): void
    {
        self::assertSame(['alpha' => 40, 'beta' => 100], WeeklyShareConfiguration::sharesOf(['alpha', 'beta'], ['alpha' => 40]));
    }

    public function testTheBoundsOfTheShareAreAccepted(): void
    {
        self::assertSame(['alpha' => 0, 'beta' => 100], WeeklyShareConfiguration::sharesOf(['alpha', 'beta'], ['alpha' => 0, 'beta' => 100]));
    }

    // The tree reads a list of entries by a name attribute, so a lone project named 0 must not be read as one.
    public function testProjectsNamedWithDigitsKeepTheirShares(): void
    {
        self::assertSame([0 => 30, 7 => 0], WeeklyShareConfiguration::sharesOf([0, 7], [0 => 30, 7 => 0]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refusedShares(): iterable
    {
        yield 'below zero' => [-1];
        yield 'above the whole week' => [101];
        yield 'a fraction' => [40.5];
        yield 'text' => ['40'];
        yield 'a boolean' => [true];
        yield 'nothing' => [null];
    }

    #[DataProvider('refusedShares')]
    public function testAShareThatIsNoWholeNumberFromZeroToHundredIsRefused(mixed $share): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches('/must be a whole number from 0 to 100/');

        WeeklyShareConfiguration::sharesOf(['alpha'], ['alpha' => $share]);
    }
}
