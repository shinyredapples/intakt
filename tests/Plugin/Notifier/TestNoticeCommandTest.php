<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Notifier;

use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Plugin\Notifier\Contract\Delivery;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Infrastructure\LedgerNotices;
use Intakt\Plugin\Notifier\UseCase\TestNotice\TestNoticeCommand;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(TestNoticeCommand::class)]
#[UsesClass(LedgerNotices::class)]
#[UsesClass(Notice::class)]
#[UsesClass(Delivery::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
final class TestNoticeCommandTest extends TestCase
{
    private ReadBackLedger $ledger;
    private MockClock $clock;

    public function testTheTestCommandPrintsDeliveredForANotifierThatConfirms(): void
    {
        $notifier = new ScriptedNotifier();

        $tester = $this->sentWith($notifier);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame("delivered through scripted\n", $tester->getDisplay());
        self::assertSame('Intakt test notice: notices reach this device.', $notifier->pushed[0]->message);
        self::assertSame(LedgerEventKind::NoticeDelivered, [...$this->ledger->readInOrder()][0]->event->kind);
    }

    public function testTheTestCommandPrintsTheReasonAndFailsForANotifierThatFails(): void
    {
        $tester = $this->sentWith(new ScriptedNotifier(Delivery::failed('scripted', 'the phone is off')));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("not delivered through scripted: the phone is off\n", $tester->getDisplay());
        self::assertSame(LedgerEventKind::NoticeDeliveryFailed, [...$this->ledger->readInOrder()][0]->event->kind);
    }

    public function testATestNoticeSentAgainLaterIsPushedAgain(): void
    {
        $notifier = new ScriptedNotifier();
        $this->sentWith($notifier);
        $this->clock->sleep(1);

        $this->sentWith($notifier);

        self::assertCount(2, $notifier->pushed);
    }

    protected function setUp(): void
    {
        $this->ledger = new ReadBackLedger(new InMemoryLedger());
        $this->clock = new MockClock('2026-12-07 10:00:00 UTC');
    }

    private function sentWith(ScriptedNotifier $notifier): CommandTester
    {
        $application = new Application();
        $application->addCommand(new TestNoticeCommand(new LedgerNotices($this->ledger, $notifier, new LockFactory(new InMemoryStore()), new NullLogger()), $this->clock));
        $tester = new CommandTester($application->find('intakt:notifier:test'));
        $tester->execute([]);

        return $tester;
    }
}
