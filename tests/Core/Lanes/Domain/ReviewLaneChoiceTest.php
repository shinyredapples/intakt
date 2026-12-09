<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ReviewLaneChoice::class)]
#[UsesClass(LookedHead::class)]
#[UsesClass(ReviewLaneHead::class)]
final class ReviewLaneChoiceTest extends TestCase
{
    public function testTheNextBackupFillsTheSlotOfALeftOutChosenHead(): void
    {
        [$first, $second, $backup, $last] = [$this->looked('1'), $this->looked('2'), $this->looked('3'), $this->looked('4')];

        $choice = new ReviewLaneChoice([$first, $second], [$backup, $last], [])->without([$first]);

        self::assertSame([[$second, $backup], [$last]], [$choice->chosen, $choice->backups]);
    }

    public function testALeftOutBackupIsNeitherChosenNorABackup(): void
    {
        [$chosen, $backup, $last] = [$this->looked('1'), $this->looked('2'), $this->looked('3')];

        $choice = new ReviewLaneChoice([$chosen], [$backup, $last], [])->without([$backup]);

        self::assertSame([[$chosen], [$last]], [$choice->chosen, $choice->backups]);
    }

    public function testALeftOutPendingHeadIsNotLookedAtAgain(): void
    {
        [$leftOut, $kept] = [$this->looked('1', HeadLook::Pending), $this->looked('2', HeadLook::Pending)];

        $choice = new ReviewLaneChoice([], [$leftOut, $kept], [$leftOut->head, $kept->head])->without([$leftOut]);

        self::assertSame([$kept->head], $choice->pending);
    }

    private function looked(string $digit, HeadLook $look = HeadLook::Finished): LookedHead
    {
        $at = new MockClock('2026-12-08 10:00:00 UTC')->now();

        return new LookedHead(new ReviewLaneHead(Uuid::v7(), 'alpha', 'https://github.com/acme/widgets/pull/'.$digit, str_repeat($digit, 40), $at, null, HeadLook::Finished === $look ? $at : null, 0, null), $look);
    }
}
