<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Forge\Contract;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(OwnerHeadDecision::class)]
final class OwnerHeadDecisionTest extends TestCase
{
    #[TestWith([OwnerDecisionKind::Approval, '09:00:01', OwnerDecisionKind::Changes, true])]
    #[TestWith([OwnerDecisionKind::Changes, '09:00:01', OwnerDecisionKind::Approval, true])]
    #[TestWith([OwnerDecisionKind::Approval, '09:00:00', OwnerDecisionKind::Changes, false])]
    #[TestWith([OwnerDecisionKind::Changes, '09:00:00', OwnerDecisionKind::Approval, true])]
    #[TestWith([OwnerDecisionKind::Approval, '09:00:00', OwnerDecisionKind::Approval, false])]
    #[TestWith([OwnerDecisionKind::Changes, '08:59:59', OwnerDecisionKind::Approval, false])]
    public function testALaterDecisionOverridesAndInOneSecondOnlyASendBackDoes(OwnerDecisionKind $kind, string $time, OwnerDecisionKind $earlier, bool $overrides): void
    {
        $decision = new OwnerHeadDecision($kind, new DateTimeImmutable('2026-11-25T'.$time.'+00:00'));

        self::assertSame($overrides, $decision->overrides(new OwnerHeadDecision($earlier, new DateTimeImmutable('2026-11-25T09:00:00+00:00'))));
    }
}
