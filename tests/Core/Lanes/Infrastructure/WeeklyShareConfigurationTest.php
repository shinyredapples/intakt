<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Infrastructure\WeeklyShareConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

#[CoversClass(WeeklyShareConfiguration::class)]
final class WeeklyShareConfigurationTest extends TestCase
{
    public function testAProjectWithoutTheSettingGetsAShareOfTwenty(): void
    {
        self::assertSame(['alpha' => ['weekly_share' => 20]], $this->processed(['alpha' => []]));
    }

    #[TestWith([0], 'zero, which pauses the project')]
    #[TestWith([100], 'the whole week')]
    public function testAShareAtEitherEndOfTheRangeIsKept(int $share): void
    {
        self::assertSame(['alpha' => ['weekly_share' => $share]], $this->processed(['alpha' => ['weekly_share' => $share]]));
    }

    #[TestWith([101], 'above one hundred')]
    #[TestWith([-1], 'below zero')]
    #[TestWith(['20'], 'a quoted number')]
    #[TestWith([20.5], 'a fraction')]
    public function testAShareThatIsNoWholeNumberFromZeroToOneHundredIsRefused(mixed $share): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processed(['alpha' => ['weekly_share' => $share]]);
    }

    /**
     * @param array<string, mixed> $projects
     *
     * @return array<string, mixed>
     */
    private function processed(array $projects): array
    {
        return new Processor()->processConfiguration(new WeeklyShareConfiguration(), [['projects' => $projects]])['projects'];
    }
}
