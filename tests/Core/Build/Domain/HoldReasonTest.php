<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Domain;

use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\HoldReason;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(HoldReason::class)]
final class HoldReasonTest extends TestCase
{
    public function testALineThatStartsWithTheMarkerAndNamesAWaitHoldsTheHead(): void
    {
        self::assertSame(HoldReason::OutsideChange, HoldReason::ofUnchangedRework($this->rework(), "Summary\nNeeds outside change: a release of the tool\n"));
    }

    public function testAHeadSentBackForRedCiIsHeldForThatReason(): void
    {
        $rework = new Rework([], null, '', [new FailedCheck('ci')]);

        self::assertSame(HoldReason::RedCi, HoldReason::ofUnchangedRework($rework, 'Needs outside change: a flaky runner'));
    }

    #[DataProvider('textsThatHoldNothing')]
    public function testTextThatIsNoMarkerLineHoldsNothing(?string $text): void
    {
        self::assertNull(HoldReason::ofUnchangedRework($this->rework(), $text));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function textsThatHoldNothing(): iterable
    {
        yield 'a mention inside a sentence' => ['I did not write Needs outside change: here.'];
        yield 'an empty marker line' => ["Needs outside change:\n"];
        yield 'a marker with only blanks' => ["Needs outside change:   \t\n"];
        yield 'an indented marker' => ['  Needs outside change: x'];
        yield 'no text' => [null];
    }

    private function rework(): Rework
    {
        return new Rework([], null, '');
    }
}
