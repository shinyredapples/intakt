<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use Intakt\Core\Dashboard\Domain\GreenHeadWait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(GreenHeadWait::class)]
final class GreenHeadWaitTest extends TestCase
{
    #[TestWith([GreenHeadWait::WaitingToStart, 'waiting to start'])]
    #[TestWith([GreenHeadWait::Queued, 'queued for review'])]
    #[TestWith([GreenHeadWait::InReview, 'in review'])]
    #[TestWith([GreenHeadWait::NotPublished, 'judged, verdict not published'])]
    #[TestWith([GreenHeadWait::EndedWithoutVerdict, 'review ended without a verdict'])]
    public function testEachWaitReasonHasItsOwnPlainWords(GreenHeadWait $reason, string $words): void
    {
        self::assertSame($words, $reason->plainWords());
    }
}
