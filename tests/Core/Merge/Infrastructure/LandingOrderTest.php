<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Contract\MarkedBlockers;
use Intakt\Core\Lanes\Contract\MarkedHeads;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingOrder;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Tests\Core\Merge\LandingRig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LandingOrder::class)]
#[UsesClass(ReadyHead::class)]
#[UsesClass(MarkedBlocker::class)]
#[UsesClass(MarkedHeads::class)]
#[UsesClass(ChangeAddress::class)]
final class LandingOrderTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/';

    public function testMarkedBlockersGoFirstAndEachGroupKeepsItsOrder(): void
    {
        $order = $this->orderOver($this->marked('alpha', self::PULL.'8', LandingRig::FIRST), $this->marked('alpha', self::PULL.'10', LandingRig::FIRST));

        self::assertSame(['8', '10', '7', '9'], $this->ordered($order, '7', '8', '9', '10'));
    }

    // The older mark too, because a slow confirmation can record it after the one of the head that landing got.
    public function testAnyRecordedMarkOfTheExactHeadCounts(): void
    {
        $order = $this->orderOver($this->marked('alpha', self::PULL.'8', LandingRig::FIRST, LandingRig::SECOND));

        self::assertSame(['8', '7'], $this->ordered($order, '7', '8'));
    }

    public function testAMarkUnderAnotherSpellingOfThePullRequestsAddressCounts(): void
    {
        $order = $this->orderOver($this->marked('alpha', 'https://github.com/Acme/Widget/pull/8/', LandingRig::FIRST));

        self::assertSame(['8', '7'], $this->ordered($order, '7', '8'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function marksOfSomethingElse(): iterable
    {
        yield 'another commit of the pull request' => ['alpha', self::PULL.'8', LandingRig::SECOND];
        yield 'the same pull request in another project' => ['beta', self::PULL.'8', LandingRig::FIRST];
        yield 'another pull request on the same commit' => ['alpha', self::PULL.'11', LandingRig::FIRST];
    }

    #[DataProvider('marksOfSomethingElse')]
    public function testAMarkOfSomethingElseOrdersNothing(string $project, string $change, string $head): void
    {
        self::assertSame(['7', '8'], $this->ordered($this->orderOver($this->marked($project, $change, $head)), '7', '8'));
    }

    public function testAHeadThatWaitsAloneReadsNoMark(): void
    {
        $marks = $this->createMock(MarkedBlockers::class);
        $marks->expects($this->never())->method('headsOfEachChange');

        self::assertSame(['7'], $this->ordered(new LandingOrder($marks), '7'));
    }

    private function orderOver(MarkedHeads ...$marked): LandingOrder
    {
        $marks = self::createStub(MarkedBlockers::class);
        $marks->method('headsOfEachChange')->willReturn(array_values($marked));

        return new LandingOrder($marks);
    }

    private function marked(string $project, string $change, string ...$heads): MarkedHeads
    {
        return new MarkedHeads($project, $change, array_values(array_map(static fn (string $head): MarkedBlocker => new MarkedBlocker($project, 12, $change, $head, new DateTimeImmutable('2026-12-19 09:00:00')), $heads)));
    }

    /**
     * @return list<string>
     */
    private function ordered(LandingOrder $order, string ...$numbers): array
    {
        $ready = array_values(array_map(static fn (string $number): ReadyHead => new ReadyHead('alpha', self::PULL.$number, LandingRig::FIRST, new DateTimeImmutable('2026-12-19 10:00:00')), $numbers));

        return array_map(static fn (ReadyHead $head): string => basename($head->change), $order->blockersFirst($ready));
    }
}
