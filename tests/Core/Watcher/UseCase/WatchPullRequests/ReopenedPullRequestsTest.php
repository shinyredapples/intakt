<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(WatcherLedger::class)]
#[UsesClass(PayloadFields::class)]
final class ReopenedPullRequestsTest extends KernelTestCase
{
    private Ledger $ledger;
    private WatcherLedger $watcher;

    public function testTheReopeningCheckReadsNoLineByItsPayloadText(): void
    {
        $this->watcher->headForgotten('alpha', $this->change('8'));

        $this->watcher->reopenedAmong('alpha', [$this->change('8'), $this->change('9')]);

        self::assertSame(['8'], $this->reopenedChanges());
    }

    public function testAReopeningNamesTheCloseItUndoes(): void
    {
        $this->watcher->headForgotten('alpha', $this->change('8'));
        $close = $this->linesOf(LedgerEventKind::HeadForgotten)[0]->id->toRfc4122();

        $this->watcher->reopenedAmong('alpha', [$this->change('8')]);

        self::assertSame($close, PayloadFields::of($this->linesOf(LedgerEventKind::HeadReopened)[0])->text('close'));
    }

    public function testAPullRequestWhoseNewestCloseIsReopenedGetsNoSecondReopening(): void
    {
        $this->watcher->headForgotten('alpha', $this->change('8'));
        $this->watcher->reopenedAmong('alpha', [$this->change('8')]);

        $this->watcher->reopenedAmong('alpha', [$this->change('8')]);

        self::assertSame(['8'], $this->reopenedChanges());
    }

    public function testAPullRequestClosedAgainAfterItsReopeningIsReopenedAgain(): void
    {
        $this->watcher->headForgotten('alpha', $this->change('8'));
        $this->watcher->reopenedAmong('alpha', [$this->change('8')]);
        $this->watcher->headForgotten('alpha', $this->change('8'));

        $this->watcher->reopenedAmong('alpha', [$this->change('8')]);

        self::assertSame(['8', '8'], $this->reopenedChanges());
    }

    public function testAPullRequestOfTheSameNumberClosedInAnotherProjectIsNotReopened(): void
    {
        $this->watcher->headForgotten('beta', $this->change('8'));

        $this->watcher->reopenedAmong('alpha', [$this->change('8')]);

        self::assertSame([], $this->reopenedChanges());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $container = self::getContainer();
        EmptyDatabase::rowsIn($container);
        $ledger = $container->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $this->ledger = $ledger;
        $this->watcher = new WatcherLedger(new PayloadScanRefusingLedger($ledger));
    }

    private function change(string $id): OpenChange
    {
        return new OpenChange(new ChangeId($id), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-11-02T09:00:00Z'));
    }

    /**
     * @return list<string|null>
     */
    private function reopenedChanges(): array
    {
        return array_map(static fn (RecordedEvent $line): ?string => PayloadFields::of($line)->text('change'), $this->linesOf(LedgerEventKind::HeadReopened));
    }

    /**
     * @return list<RecordedEvent>
     */
    private function linesOf(LedgerEventKind $kind): array
    {
        return iterator_to_array($this->ledger->readOfKind($kind), false);
    }
}
