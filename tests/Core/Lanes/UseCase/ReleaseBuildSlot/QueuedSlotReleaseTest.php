<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ReleaseBuildSlot;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\QueuedSlotRelease;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[CoversClass(QueuedSlotRelease::class)]
#[UsesClass(ReleaseBuildSlot::class)]
#[UsesClass(SlotClaim::class)]
final class QueuedSlotReleaseTest extends TestCase
{
    #[TestWith([BuildEnd::Pushed, 'the build pushed its change'])]
    #[TestWith([BuildEnd::Failed, 'the build failed'])]
    #[TestWith([BuildEnd::Asked, 'the build asked a question'])]
    #[TestWith([BuildEnd::NotStarted, 'the build could not start'])]
    public function testAnEndedBuildQueuesOneReleaseNamingItsClaimAndEnd(BuildEnd $end, string $reason): void
    {
        $claimedAt = new DateTimeImmutable('2026-12-07T10:00:00.000250Z');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')->with(new ReleaseBuildSlot('alpha', 2, 7, $reason, $end, $claimedAt))->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        new QueuedSlotRelease($bus)->release(new SlotClaim('alpha', 7, 2, $claimedAt), $end);
    }
}
