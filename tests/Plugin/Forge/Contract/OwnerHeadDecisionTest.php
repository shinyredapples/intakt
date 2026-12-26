<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Forge\Contract;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(OwnerHeadDecision::class)]
final class OwnerHeadDecisionTest extends TestCase
{
    #[DataProvider('twoDecisions')]
    public function testALaterDecisionOverridesAndInOneSecondOnlyASendBackDoes(OwnerHeadDecision $decision, OwnerHeadDecision $before, bool $overrides): void
    {
        self::assertSame($overrides, $decision->overrides($before));
    }

    /**
     * @return iterable<string, array{OwnerHeadDecision, OwnerHeadDecision, bool}>
     */
    public static function twoDecisions(): iterable
    {
        $nine = new DateTimeImmutable('2026-11-25T09:00:00+00:00');
        $approval = new OwnerHeadDecision(OwnerDecisionKind::Approval, $nine);
        $changes = new OwnerHeadDecision(OwnerDecisionKind::Changes, $nine);
        $later = new DateTimeImmutable('2026-11-25T09:00:01+00:00');
        yield 'an approval a second after a send-back' => [new OwnerHeadDecision(OwnerDecisionKind::Approval, $later), $changes, true];
        yield 'a send-back a second after an approval' => [new OwnerHeadDecision(OwnerDecisionKind::Changes, $later), $approval, true];
        yield 'an approval in the second of a send-back' => [$approval, $changes, false];
        yield 'a send-back in the second of an approval' => [$changes, $approval, true];
        yield 'the same approval read again' => [$approval, $approval, false];
        yield 'the same send-back read again' => [$changes, $changes, false];
        yield 'a send-back a second before an approval' => [new OwnerHeadDecision(OwnerDecisionKind::Changes, new DateTimeImmutable('2026-11-25T08:59:59+00:00')), $approval, false];
    }

    #[TestWith([OwnerDecisionKind::Approval, new DateTimeImmutable('2026-11-25T09:00:00+00:00'), true])]
    #[TestWith([OwnerDecisionKind::Approval, new DateTimeImmutable('2026-11-25T08:59:59+00:00'), false])]
    #[TestWith([OwnerDecisionKind::Approval, null, false])]
    #[TestWith([OwnerDecisionKind::Changes, new DateTimeImmutable('2026-11-25T09:00:01+00:00'), false])]
    public function testOnlyAnApprovalGivenUpToTheVoidedMomentIsVoided(OwnerDecisionKind $kind, ?DateTimeImmutable $until, bool $voided): void
    {
        self::assertSame($voided, new OwnerHeadDecision($kind, new DateTimeImmutable('2026-11-25T09:00:00+00:00'))->isVoidedBy($until));
    }
}
