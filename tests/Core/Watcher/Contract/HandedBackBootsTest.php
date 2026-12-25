<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Watcher\Contract\HandedBackBoot;
use Intakt\Core\Watcher\Contract\HandedBackBoots;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HandedBackBoots::class)]
#[CoversClass(HandedBackBoot::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(WatcherLineSubject::class)]
#[UsesClass(PayloadFields::class)]
final class HandedBackBootsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string OTHER_HEAD = '0123456789abcdef0123456789abcdef01234567';
    private const string RETRY_AT = '2026-12-24T10:02:00+00:00';

    private InMemoryLedger $ledger;

    public function testAFailedBootWithoutARetryIsHandedBackWithItsReason(): void
    {
        $this->red('composer install failed');

        self::assertSame('composer install failed', $this->reason());
    }

    public function testAFailedBootThatWaitsForItsRetryIsNotHandedBack(): void
    {
        $this->red('the download was refused', self::RETRY_AT);

        self::assertNull($this->reason());
    }

    public function testAHeadWhoseRetriesRanOutIsHandedBackWithTheReasonOfItsHandBack(): void
    {
        $this->red('the download was refused', self::RETRY_AT);
        $this->red('the download was refused; the last of its 3 retries did not recover it');

        self::assertSame('the download was refused; the last of its 3 retries did not recover it', $this->reason());
    }

    // The comment itself makes the forge list the pull request again, so a reason worded anew by each boot must not become an answer each time.
    public function testAHeadThatFailsAgainAfterItsHandBackKeepsItsFirstReason(): void
    {
        $this->red('first wording');
        $this->red('second wording');

        self::assertSame('first wording', $this->reason());
    }

    public function testAHeadThatGotARoundAfterItsHandBackIsNoLongerHandedBack(): void
    {
        $this->red('composer install failed');
        $this->line(LedgerEventKind::RoundQueued);

        self::assertNull($this->reason());
    }

    // Spelled otherwise, because the lane records the pull request as the caller that queued the head named it.
    #[TestWith([LedgerEventKind::ReviewCyclesHandedOver])]
    #[TestWith([LedgerEventKind::CiStartHandedOver])]
    #[TestWith([LedgerEventKind::HeadSplitRequested])]
    public function testAHeadTheLaneHandedOverAfterItsHandBackNoLongerWaitsForItsBoot(LedgerEventKind $handOver): void
    {
        $this->red('composer install failed');
        $this->append($handOver, ['project' => 'alpha', 'change' => 'https://github.com/Acme/widgets/pull/7/', 'head' => self::HEAD]);

        self::assertNull($this->reason());
    }

    /**
     * @param array<string, string> $between
     */
    #[TestWith([LedgerEventKind::ReviewCyclesHandedOver, []])]
    #[TestWith([LedgerEventKind::RoundQueued, []])]
    #[TestWith([LedgerEventKind::HeadRed, ['read_again_at' => self::RETRY_AT]])]
    #[TestWith([LedgerEventKind::HeadRed, ['cause' => 'boot_failed', 'reason' => 'refused', 'read_again_at' => self::RETRY_AT]])]
    public function testAHandBackAfterAnotherHandOverARoundRedCiOrARetryHasItsOwnReason(LedgerEventKind $kind, array $between): void
    {
        $this->red('first wording');
        $this->line($kind, $between);
        $this->red('second wording');

        self::assertSame('second wording', $this->reason());
    }

    /**
     * @param array<string, string> $ci
     */
    #[TestWith([[]])]
    #[TestWith([['cause' => 'ci_cancelled', 'reason' => 'The run was cancelled.']])]
    public function testAHeadWithRedCiIsNotHandedBackForItsBoot(array $ci): void
    {
        $this->red('composer install failed');
        $this->line(LedgerEventKind::HeadRed, $ci);

        self::assertNull($this->reason());
    }

    #[TestWith(['beta', self::PULL, self::HEAD])]
    #[TestWith(['alpha', 'https://github.com/acme/widgets/pull/70', self::HEAD])]
    #[TestWith(['alpha', self::PULL, self::OTHER_HEAD])]
    public function testAHandBackOfAnotherProjectChangeOrHeadIsNotThisHeads(string $project, string $change, string $head): void
    {
        $this->red('composer install failed');

        self::assertNull(new HandedBackBoots($this->ledger)->of($project, $change, $head));
    }

    public function testARoundOfAnotherChangeAtTheSameHeadLeavesTheHandBack(): void
    {
        $this->red('composer install failed');
        $this->append(LedgerEventKind::RoundQueued, ['project' => 'alpha', 'change' => 'https://github.com/acme/widgets/pull/8', 'head' => self::HEAD]);

        self::assertSame('composer install failed', $this->reason());
    }

    public function testAHandBackWithoutAReadableReasonHasAnEmptyOne(): void
    {
        $this->line(LedgerEventKind::HeadRed, ['cause' => 'boot_failed']);

        self::assertSame('', $this->reason());
    }

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
    }

    private function red(string $reason, ?string $readAgainAt = null): void
    {
        $this->line(LedgerEventKind::HeadRed, ['read_again_at' => $readAgainAt, 'cause' => 'boot_failed', 'reason' => $reason]);
    }

    /**
     * @param array<string, string|null> $fields
     */
    private function line(LedgerEventKind $kind, array $fields = []): void
    {
        $this->append($kind, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, ...$fields]);
    }

    /**
     * @param array<string, string|null> $payload
     */
    private function append(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), WatcherLineSubject::of((string) $payload['project'], (string) $payload['change'])))->succeeded());
    }

    private function reason(): ?string
    {
        return new HandedBackBoots($this->ledger)->of('alpha', self::PULL, self::HEAD)?->reason;
    }
}
