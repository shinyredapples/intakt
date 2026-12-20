<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Infrastructure\TransientCiRerunConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

#[CoversClass(TransientCiRerunConfiguration::class)]
final class TransientCiRerunConfigurationTest extends TestCase
{
    public function testAProjectWithoutTheSettingRerunsItsTransientFailures(): void
    {
        self::assertSame(['alpha' => true], TransientCiRerunConfiguration::ownersOf(['alpha'], []));
    }

    public function testFalseLeavesTheRerunsOfOneProjectToAnotherController(): void
    {
        self::assertSame(['alpha' => false, 'beta' => true], TransientCiRerunConfiguration::ownersOf(['alpha', 'beta'], ['alpha' => false]));
    }

    public function testProjectsNamedWithDigitsKeepTheirSettings(): void
    {
        self::assertSame([0 => false, 7 => true], TransientCiRerunConfiguration::ownersOf([0, 7], [0 => false]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refusedSettings(): iterable
    {
        yield 'text' => ['false'];
        yield 'a number' => [0];
        yield 'nothing' => [null];
        yield 'a list' => [[]];
    }

    #[DataProvider('refusedSettings')]
    public function testASettingThatIsNotTrueOrFalseStopsTheBoot(mixed $setting): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches('/\(rerun_transient_ci\) must be true or false/');

        TransientCiRerunConfiguration::ownersOf(['alpha'], ['alpha' => $setting]);
    }
}
