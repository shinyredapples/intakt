<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\OutageNotice;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Dashboard\Domain\Character;
use Intakt\Core\Dashboard\Domain\HandOverItem;
use Intakt\Core\Dashboard\Domain\WaitingItem;
use Intakt\Core\Maintainer\Contract\AdvisoryAlert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WaitingItem::class)]
#[UsesClass(HandOverItem::class)]
#[UsesClass(OutcomeCause::class)]
#[UsesClass(OutageNotice::class)]
#[UsesClass(Account::class)]
#[UsesClass(AdvisoryAlert::class)]
final class WaitingItemTest extends TestCase
{
    public function testAHandOverItemNamesItsTaskProjectAndCauseAndWaitsSinceItsHandOver(): void
    {
        $since = new DateTimeImmutable('2026-11-02T09:00:00+00:00');

        $item = WaitingItem::ofHandOver(new HandOverItem('alpha', 7, OutcomeCause::ReviewCycles, $since));

        self::assertSame(['Issue 7 of alpha was handed over to you (review_cycles)', 'alpha', $since, null, Character::Developer], [$item->lead, $item->project, $item->since, $item->link, $item->character]);
    }

    public function testACompletedHandOverSaysTheIssueWasLabelledAndCommentedOn(): void
    {
        $since = new DateTimeImmutable('2026-11-02T09:00:00+00:00');

        $item = WaitingItem::ofHandOver(new HandOverItem('alpha', 7, OutcomeCause::ReviewCycles, $since, $since));

        self::assertStringContainsString('labelled the issue and commented once why', $item->consequence);
    }

    public function testAHandOverWithoutItsCompletionSaysItIsNotFinishedAndClaimsNoLabelOrComment(): void
    {
        $item = WaitingItem::ofHandOver(new HandOverItem('alpha', 7, OutcomeCause::ReviewCycles, new DateTimeImmutable('2026-11-02T09:00:00+00:00')));

        self::assertStringContainsString('the hand-over is not finished: Intakt has not confirmed that it labelled the issue and commented on it, so the label or the comment may be missing', $item->consequence);
        self::assertStringNotContainsString('labelled the issue and commented once', $item->consequence);
    }

    public function testAnAdvisoryBlockerItemWaitsSinceItsFilingForTheSecurityEngineerAndLinksToItsIssue(): void
    {
        $since = new DateTimeImmutable('2026-11-02T09:00:00+00:00');

        $item = WaitingItem::ofAdvisoryBlocker(new AdvisoryAlert('alpha', 5, 'https://github.com/acme/widget/issues/5', $since));

        self::assertSame(['Advisory blocker #5 of alpha waits for a repair', 'alpha', $since, 'https://github.com/acme/widget/issues/5', Character::SecurityEngineer], [$item->lead, $item->project, $item->since, $item->link, $item->character]);
        self::assertStringContainsString('No build starts by itself. A repair you start yourself needs no free build slot.', $item->consequence);
        self::assertStringEndsWith('This card leaves once Intakt sees that the issue is closed.', $item->linkOutcome);
    }

    public function testAnOutageItemBelongsToNoProject(): void
    {
        self::assertNull(WaitingItem::ofOutage($this->outage(), null)->project);
    }

    public function testAnOutageItemLinksToTheStatusPageItIsGiven(): void
    {
        $item = WaitingItem::ofOutage($this->outage(), 'https://status.example');

        self::assertSame('https://status.example', $item->link);
        self::assertSame('Open the provider\'s status page', $item->linkLabel);
    }

    public function testAnOutageItemWithoutAStatusPageLinksToTheBoard(): void
    {
        $item = WaitingItem::ofOutage($this->outage(), null);

        self::assertNull($item->link);
        self::assertSame('See the queue on the board', $item->linkLabel);
    }

    // The line under the link says what the tap shows and that the card goes by itself, because the card offers no button that ends it.
    #[DataProvider('linkOutcomes')]
    public function testAnOutageLinkSaysWhatItShowsAndThatTheCardLeavesWhenReadingsReturn(?string $statusPage, string $expected): void
    {
        $item = WaitingItem::ofOutage($this->outage(), $statusPage);

        self::assertSame($expected.' This card leaves when readings return.', $item->linkOutcome);
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function linkOutcomes(): iterable
    {
        yield 'status page' => ['https://status.example', 'Shows whether the provider reports trouble.'];
        yield 'board' => [null, 'Shows the build queue on the board.'];
    }

    public function testTheMaintainerWaitsOnTheOwnerForAnOutage(): void
    {
        self::assertSame(Character::Maintainer, WaitingItem::ofOutage($this->outage(), null)->character);
    }

    public function testAnOutageItemNamesTheAccountAndPromisesNoRunningBuilds(): void
    {
        $item = WaitingItem::ofOutage($this->outage(), null);

        self::assertStringContainsString('claude_code.main', $item->lead);
        self::assertStringContainsString('08:00 UTC', $item->lead);
        self::assertStringNotContainsString('keep running', $item->consequence);
        self::assertStringContainsString('none while any of its five-hour or weekly windows that has not reset yet stands at its limit', $item->consequence);
    }

    #[DataProvider('waits')]
    public function testTheWaitIsTheWholeUnitsSinceTheItemAppeared(DateTimeImmutable $now, string $expected): void
    {
        $item = $this->itemOf();

        self::assertSame($expected, $item->waitingFor($now));
    }

    /**
     * @return iterable<string, array{DateTimeImmutable, string}>
     */
    public static function waits(): iterable
    {
        yield 'under a minute' => [new DateTimeImmutable('2026-11-02T11:00:59+00:00'), 'Waiting less than a minute'];
        yield 'a clock behind the notice' => [new DateTimeImmutable('2026-11-02T10:00:00+00:00'), 'Waiting less than a minute'];
        yield 'minutes' => [new DateTimeImmutable('2026-11-02T11:52:30+00:00'), 'Waiting 52 min'];
        yield 'hours and minutes' => [new DateTimeImmutable('2026-11-02T15:12:00+00:00'), 'Waiting 4 h 12 min'];
        yield 'days and hours' => [new DateTimeImmutable('2026-11-04T14:30:00+00:00'), 'Waiting 2 d 3 h'];
    }

    private function itemOf(): WaitingItem
    {
        return new WaitingItem('Lead', 'Consequence', new DateTimeImmutable('2026-11-02T11:00:00+00:00'), 'Open the status page', 'https://status.example', 'Shows whether the provider reports trouble.', Character::Maintainer);
    }

    private function outage(): OutageNotice
    {
        return new OutageNotice(new Account(Provider::ClaudeCode, 'main'), new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T11:00:00+00:00'));
    }
}
