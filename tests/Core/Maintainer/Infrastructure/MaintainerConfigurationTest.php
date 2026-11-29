<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\Infrastructure;

use Intakt\Core\Maintainer\Infrastructure\MaintainerConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

#[CoversClass(MaintainerConfiguration::class)]
final class MaintainerConfigurationTest extends TestCase
{
    public function testLeftOutTheUrgentShareIsExactlyAThird(): void
    {
        self::assertSame(1 / 3, $this->urgentShareOf([]));
    }

    public function testTheOwnerSetsTheUrgentShare(): void
    {
        self::assertSame(0.5, $this->urgentShareOf(['maintainer' => ['urgent_share' => 0.5]]));
    }

    public function testAWholeNumberAtTheUpperBoundIsTaken(): void
    {
        self::assertSame(1.0, $this->urgentShareOf(['maintainer' => ['urgent_share' => 1]]));
    }

    public function testAShareAboveOneIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->urgentShareOf(['maintainer' => ['urgent_share' => 1.5]]);
    }

    public function testANegativeShareIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->urgentShareOf(['maintainer' => ['urgent_share' => -0.1]]);
    }

    public function testAShareThatIsNoNumberIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->urgentShareOf(['maintainer' => ['urgent_share' => 'a third']]);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function urgentShareOf(array $settings): mixed
    {
        /** @var array{maintainer: array{urgent_share: mixed}} $processed */
        $processed = new Processor()->processConfiguration(new MaintainerConfiguration(), [$settings]);

        return $processed['maintainer']['urgent_share'];
    }
}
