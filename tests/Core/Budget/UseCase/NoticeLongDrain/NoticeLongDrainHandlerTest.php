<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\NoticeLongDrain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\UseCase\NoticeLongDrain\NoticeLongDrainHandler;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Contract\Notices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(NoticeLongDrainHandler::class)]
#[UsesClass(Notice::class)]
final class NoticeLongDrainHandlerTest extends TestCase
{
    public function testADrainOlderThanTwoHoursSendsAnOwnerNotice(): void
    {
        $sent = [];

        $this->handler(new DateTimeImmutable('2026-12-08T08:00:00Z'), '2026-12-08 10:00:00 UTC', $sent)();

        self::assertCount(1, $sent);
        self::assertSame(NoticeKind::Owner, $sent[0]->kind);
    }

    public function testADrainJustUnderTwoHoursSendsNothing(): void
    {
        $sent = [];

        $this->handler(new DateTimeImmutable('2026-12-08T08:00:01Z'), '2026-12-08 10:00:00 UTC', $sent)();

        self::assertSame([], $sent);
    }

    public function testNoDrainSendsNothing(): void
    {
        $sent = [];

        $this->handler(null, '2026-12-08 10:00:00 UTC', $sent)();

        self::assertSame([], $sent);
    }

    public function testEachDrainEpisodeHasItsOwnNoticeKey(): void
    {
        $sent = [];

        $this->handler(new DateTimeImmutable('2026-12-01T08:00:00Z'), '2026-12-08 10:00:00 UTC', $sent)();
        $this->handler(new DateTimeImmutable('2026-12-08T07:00:00Z'), '2026-12-08 10:00:00 UTC', $sent)();

        self::assertNotSame($sent[0]->key(), $sent[1]->key());
    }

    /**
     * @param list<Notice> $sent
     */
    private function handler(?DateTimeImmutable $since, string $now, array &$sent): NoticeLongDrainHandler
    {
        $controls = $this->createStub(OwnerControls::class);
        $controls->method('drainedSince')->willReturn($since);
        $notices = $this->createStub(Notices::class);
        $notices->method('send')->willReturnCallback(static function (Notice $notice) use (&$sent) {
            $sent[] = $notice;

            return null;
        });

        return new NoticeLongDrainHandler($controls, $notices, new MockClock($now));
    }
}
