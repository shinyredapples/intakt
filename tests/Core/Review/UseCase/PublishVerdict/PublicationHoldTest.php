<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\PublicationBusy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(ChangePublications::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(PublicationBusy::class)]
final class PublicationHoldTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    public function testAHeldChangeRefusesItsPublication(): void
    {
        $publications = new ChangePublications(new LockFactory(new InMemoryStore()));
        $hold = $publications->tryToHold('intakt', self::PULL);
        self::assertInstanceOf(LockInterface::class, $hold);

        $this->expectException(PublicationBusy::class);

        $publications->whileHeld('intakt', self::PULL, static fn (): null => null);
    }

    public function testAChangeWhosePublicationIsOnTheWayCannotBeHeld(): void
    {
        $publications = new ChangePublications(new LockFactory(new InMemoryStore()));
        $hold = false;

        $publications->whileHeld('intakt', self::PULL, static function () use ($publications, &$hold): void {
            $hold = $publications->tryToHold('intakt', self::PULL);
        });

        self::assertNull($hold);
    }

    public function testAReleasedHoldLetsThePublicationThrough(): void
    {
        $publications = new ChangePublications(new LockFactory(new InMemoryStore()));
        $published = false;

        $publications->tryToHold('intakt', self::PULL)?->release();
        $publications->whileHeld('intakt', self::PULL, static function () use (&$published): void {
            $published = true;
        });

        self::assertTrue($published);
    }

    public function testAnotherChangeIsHeldWhileOneIsPublished(): void
    {
        $publications = new ChangePublications(new LockFactory(new InMemoryStore()));
        $hold = null;

        $publications->whileHeld('intakt', self::PULL, static function () use ($publications, &$hold): void {
            $hold = $publications->tryToHold('intakt', 'https://github.com/acme/widgets/pull/8');
        });

        self::assertInstanceOf(LockInterface::class, $hold);
    }
}
