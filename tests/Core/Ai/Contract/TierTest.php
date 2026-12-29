<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Contract;

use Intakt\Core\Ai\Contract\Tier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Tier::class)]
final class TierTest extends TestCase
{
    /**
     * @param list<Tier> $fitting
     */
    #[TestWith([Tier::Light, [Tier::Light, Tier::Standard, Tier::Strong]])]
    #[TestWith([Tier::Standard, [Tier::Standard, Tier::Strong]])]
    #[TestWith([Tier::Strong, [Tier::Strong]])]
    public function testATierIsFollowedByTheStrongerOnesOnlyWithTheCheapestFirst(Tier $tier, array $fitting): void
    {
        self::assertSame($fitting, $tier->andStronger());
    }
}
