<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Clock\MockClock;

#[CoversClass(ReviewLaneHeads::class)]
final class ReviewLaneHeadsChosenPendingOverlapTest extends KernelTestCase
{
    public function testAnOverlappingTurnLeavesPreviouslyChosenHeadsDue(): void
    {
        $store = new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $change = new ChangeId('7');
        $commit = new CommitId(str_repeat('a', 40));
        foreach (['first', 'second'] as $project) {
            $store->queue(new PushedHead($project, $change, $commit), $clock->now());
            $head = $store->queued($project, $change) ?? throw new LogicException('The head was queued.');
            $store->recordPending($head, $clock->now(), (int) $store->startLook($head));
            $clock->sleep(1);
        }

        $clock->sleep(1800);
        [$first, $second] = $store->due($clock->now());
        [$olderFirst, $olderSecond] = $store->due($clock->now());
        $wide = new ReviewLaneChoice([new LookedHead($first, HeadLook::Pending), new LookedHead($second, HeadLook::Pending)], [], []);
        $narrow = new ReviewLaneChoice([new LookedHead($olderFirst, HeadLook::Pending)], [new LookedHead($olderSecond, HeadLook::Pending)], [$olderSecond]);
        $later = $clock->now()->modify('+60 seconds');

        self::assertSame([$first, $second], $store->chooseAllForReview($wide, $later));
        $store->chooseAllForReview($narrow, $later);
        self::assertContains('second', array_column($store->due($clock->now()), 'project'));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
    }
}
