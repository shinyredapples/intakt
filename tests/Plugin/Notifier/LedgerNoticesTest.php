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
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Infrastructure\LedgerNotices;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Core\Build\UseCase\SizeTask\KindRefusingLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\Log\AssertsLoggedErrors;
use Intakt\Tests\Support\Log\LogRecords;
use Intakt\Tests\Support\Log\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(LedgerNotices::class)]
#[CoversClass(Notice::class)]
#[CoversClass(Delivery::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
final class LedgerNoticesTest extends TestCase
{
    use AssertsLoggedErrors;

    private ReadBackLedger $ledger;
    private LockFactory $locks;

    public function testAnOwnerNoticeIsPushedOnceAndItsDeliveryIsRecorded(): void
    {
        $notifier = new ScriptedNotifier();

        $delivery = $this->notices($notifier)->send($this->notice('state-1'));

        self::assertTrue($delivery?->confirmed());
        self::assertCount(1, $notifier->pushed);
        self::assertSame([LedgerEventKind::NoticeSending, LedgerEventKind::NoticeDelivered], $this->kinds());
        self::assertSame('{"project":"alpha","item":"#7","kind":"owner","attempt":"1"}', $this->rows()[0]->event->payload);
        self::assertSame('{"project":"alpha","item":"#7","kind":"owner","attempt":"1","notifier":"scripted"}', $this->rows()[1]->event->payload);
        self::assertSame($this->notice('state-1')->key(), $this->rows()[1]->event->subject);
    }

    public function testANoticeWhoseKeyAlreadyHasAConfirmedDeliveryIsNotPushedAgain(): void
    {
        $notifier = new ScriptedNotifier();
        $this->notices($notifier)->send($this->notice('state-1'));

        $again = $this->notices($notifier)->send($this->notice('state-1'));

        self::assertNull($again);
        self::assertCount(1, $notifier->pushed);
        self::assertSame([LedgerEventKind::NoticeSending, LedgerEventKind::NoticeDelivered], $this->kinds());
    }

    public function testTheSameItemInANewStateIsPushedAgain(): void
    {
        $notifier = new ScriptedNotifier();
        $this->notices($notifier)->send($this->notice('state-1'));

        $this->notices($notifier)->send($this->notice('state-2'));

        self::assertCount(2, $notifier->pushed);
    }

    public function testANoticeOfKindInfoOrMaintainerIsNeverPushed(): void
    {
        $notifier = new ScriptedNotifier();

        $info = $this->notices($notifier)->send(new Notice(NoticeKind::Info, 'alpha', '#7', 'state-1', 'progress'));
        $maintainer = $this->notices($notifier)->send(new Notice(NoticeKind::Maintainer, 'alpha', '#7', 'state-1', 'a maintainer item'));

        self::assertNull($info);
        self::assertNull($maintainer);
        self::assertSame([], $notifier->pushed);
        self::assertSame([], $this->kinds());
    }

    public function testAFailedPushIsRecordedAsNotDeliveredAndDoesNotRaise(): void
    {
        $notifier = new ScriptedNotifier(Delivery::failed('scripted', 'the phone is off'));

        $delivery = $this->notices($notifier)->send($this->notice('state-1'));

        self::assertFalse($delivery?->confirmed());
        self::assertSame('the phone is off', $delivery->failure);
        self::assertSame([LedgerEventKind::NoticeSending, LedgerEventKind::NoticeDeliveryFailed], $this->kinds());
        self::assertSame('{"project":"alpha","item":"#7","kind":"owner","attempt":"1","notifier":"scripted","reason":"the phone is off"}', $this->rows()[1]->event->payload);
    }

    public function testAFailureRecordedBeforeAttemptsWereRecordedDoesNotHideANewerPushWhoseDeliveryRowWasRefused(): void
    {
        $ledger = new KindRefusingLedger($this->ledger);
        $legacy = new LedgerEvent(LedgerEventKind::NoticeDeliveryFailed, '{"project":"alpha","item":"#7","kind":"owner","notifier":"scripted","reason":"offline"}', $this->notice('state-1')->key());
        self::assertTrue($ledger->append($legacy)->succeeded());
        $notifier = new ScriptedNotifier();
        $notices = new LedgerNotices($ledger, $notifier, $this->locks, new RecordingLogger(LogRecords::ofThisRun() ?? self::fail('No test log records.')));
        $ledger->refused = LedgerEventKind::NoticeDelivered;
        $notices->send($this->notice('state-1'));
        self::assertLoggedError('warning', 'The delivery of notice #7 of alpha through scripted was not recorded: the ledger is down');
        $ledger->refused = null;

        $again = $notices->send($this->notice('state-1'));

        self::assertNull($again);
        self::assertCount(1, $notifier->pushed);
    }

    public function testAnUnnumberedAttemptWhoseUnnumberedFailureWasRecordedIsPushedOnceMore(): void
    {
        $ledger = new KindRefusingLedger($this->ledger);
        $key = $this->notice('state-1')->key();
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::NoticeSending, '{"project":"alpha","item":"#7","kind":"owner"}', $key))->succeeded());
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::NoticeDeliveryFailed, '{"project":"alpha","item":"#7","kind":"owner","notifier":"scripted","reason":"offline"}', $key))->succeeded());
        $notifier = new ScriptedNotifier();
        $notices = new LedgerNotices($ledger, $notifier, $this->locks, new NullLogger());
        $ledger->refused = LedgerEventKind::NoticeDelivered;
        $notices->send($this->notice('state-1'));
        $ledger->refused = null;

        $notices->send($this->notice('state-1'));

        self::assertCount(1, $notifier->pushed);
    }

    public function testAnAttemptRowWithoutAnAttemptNumberOrAFailureCountsAsPushed(): void
    {
        $notifier = new ScriptedNotifier();
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::NoticeSending, '{"project":"alpha","item":"#7","kind":"owner"}', $this->notice('state-1')->key()))->succeeded());

        $delivery = $this->notices($notifier)->send($this->notice('state-1'));

        self::assertNull($delivery);
        self::assertSame([], $notifier->pushed);
    }

    public function testANoticeWhosePushFailedIsPushedAgainUntilOneIsConfirmed(): void
    {
        $notifier = new ScriptedNotifier(Delivery::failed('scripted', 'the phone is off'), Delivery::delivered('scripted'));
        $this->notices($notifier)->send($this->notice('state-1'));

        $this->notices($notifier)->send($this->notice('state-1'));
        $this->notices($notifier)->send($this->notice('state-1'));

        self::assertCount(2, $notifier->pushed);
        self::assertSame([LedgerEventKind::NoticeSending, LedgerEventKind::NoticeDeliveryFailed, LedgerEventKind::NoticeSending, LedgerEventKind::NoticeDelivered], $this->kinds());
    }

    public function testANoticeAnotherSenderHoldsIsNotPushed(): void
    {
        $notifier = new ScriptedNotifier();
        $held = $this->locks->createLock('notice-lock-'.$this->notice('state-1')->key());
        $held->acquire();

        $delivery = $this->notices($notifier)->send($this->notice('state-1'));

        self::assertNull($delivery);
        self::assertSame([], $notifier->pushed);
    }

    public function testADeliveryTheLedgerRefusesIsLoggedAndStillReturned(): void
    {
        $this->ledger = new ReadBackLedger(new InMemoryLedger(1));
        $notifier = new ScriptedNotifier();

        $delivery = $this->notices($notifier)->send($this->notice('state-1'));

        self::assertTrue($delivery?->confirmed());
        self::assertLoggedError('warning', 'The delivery of notice #7 of alpha through scripted was not recorded: the ledger is down');
    }

    public function testAConfirmedPushWhoseDeliveryRowTheLedgerRefusedIsNotPushedAgain(): void
    {
        $this->ledger = new ReadBackLedger(new InMemoryLedger(1));
        $notifier = new ScriptedNotifier();
        $this->notices($notifier)->send($this->notice('state-1'));
        self::assertLoggedError('warning', 'The delivery of notice #7 of alpha through scripted was not recorded: the ledger is down');

        $again = $this->notices($notifier)->send($this->notice('state-1'));

        self::assertNull($again);
        self::assertCount(1, $notifier->pushed);
    }

    public function testANoticeWhoseAttemptTheLedgerRefusesIsNotPushedOnAnySend(): void
    {
        $this->ledger = new ReadBackLedger(new InMemoryLedger(0));
        $notifier = new ScriptedNotifier();

        $first = $this->notices($notifier)->send($this->notice('state-1'));
        $second = $this->notices($notifier)->send($this->notice('state-1'));

        self::assertNull($first);
        self::assertNull($second);
        self::assertSame([], $notifier->pushed);
        self::assertLoggedError('warning', 'Notice #7 of alpha was not pushed, because its attempt was not recorded: the ledger is down');
        self::assertLoggedError('warning', 'Notice #7 of alpha was not pushed, because its attempt was not recorded: the ledger is down');
    }

    public function testTheKeyOfANoticeDoesNotCollideWithAShiftedSplit(): void
    {
        $one = new Notice(NoticeKind::Owner, 'alpha', 'b7', 'state', 'text');
        $other = new Notice(NoticeKind::Owner, 'alphab', '7', 'state', 'text');

        self::assertNotSame($one->key(), $other->key());
    }

    public function testTheKeyOfANoticeIgnoresItsWording(): void
    {
        $one = new Notice(NoticeKind::Owner, 'alpha', '#7', 'state', 'text');
        $other = new Notice(NoticeKind::Owner, 'alpha', '#7', 'state', 'other text');

        self::assertSame($one->key(), $other->key());
    }

    protected function setUp(): void
    {
        $this->ledger = new ReadBackLedger(new InMemoryLedger());
        $this->locks = new LockFactory(new InMemoryStore());
    }

    private function notices(ScriptedNotifier $notifier): LedgerNotices
    {
        return new LedgerNotices($this->ledger, $notifier, $this->locks, new RecordingLogger(LogRecords::ofThisRun() ?? self::fail('No test log records.')));
    }

    private function notice(string $state): Notice
    {
        return new Notice(NoticeKind::Owner, 'alpha', '#7', $state, 'Task #7 of alpha needs you.');
    }

    /**
     * @return list<LedgerEventKind>
     */
    private function kinds(): array
    {
        return array_map(static fn (RecordedEvent $recorded): LedgerEventKind => $recorded->event->kind, $this->rows());
    }

    /**
     * @return list<RecordedEvent>
     */
    private function rows(): array
    {
        return [...$this->ledger->readInOrder()];
    }
}
