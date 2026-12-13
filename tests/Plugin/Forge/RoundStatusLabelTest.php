<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Forge;

use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Plugin\Forge\Contract\RoundStatusLabel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RoundStatusLabel::class)]
final class RoundStatusLabelTest extends TestCase
{
    public function testEveryStoredStatusHasItsStatusLabel(): void
    {
        self::assertSame(
            ['in-review' => RoundStatusLabel::InReview, 'with-builder' => RoundStatusLabel::InReview, 'approved' => RoundStatusLabel::InReview, 'waiting-on-you' => RoundStatusLabel::WaitingOnYou],
            array_combine(array_column(ReviewStatus::cases(), 'value'), array_map(RoundStatusLabel::of(...), ReviewStatus::cases())),
        );
    }
}
