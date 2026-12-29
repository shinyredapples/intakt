<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Maintainer\Contract\AdvisoryAlert;
use Intakt\Core\Maintainer\Infrastructure\LedgerAdvisoryAlerts;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[CoversClass(LedgerAdvisoryAlerts::class)]
#[CoversClass(AdvisoryAlert::class)]
#[UsesClass(WatchedRepositories::class)]
final class LedgerAdvisoryAlertsTest extends TestCase
{
    private DashboardLedger $ledger;
    private BufferingLogger $log;

    public function testAFiledIssueStandsWithItsLinkUntilItsAlertEnds(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->ledger->fileAdvisoryBlocker('beta', 5, new DateTimeImmutable('2026-10-28T11:30:00+00:00'));
        $ofAlpha = new AdvisoryAlert('alpha', 5, 'https://github.com/acme/widget/issues/5', new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $ofBeta = new AdvisoryAlert('beta', 5, 'https://github.com/acme/gadget/issues/5', new DateTimeImmutable('2026-10-28T11:30:00+00:00'));
        self::assertEquals([$ofAlpha, $ofBeta], $this->alerts()->standingOldestFirst());

        self::assertTrue($this->alerts()->end($ofAlpha));

        self::assertEquals([$ofBeta], $this->alerts()->standingOldestFirst());
    }

    public function testTheSameIssueFoundAgainForALaterFailureStandsOnceSinceItsFirstFiling(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:40:00+00:00'));

        self::assertSame(['2026-10-28T11:00:00+00:00'], $this->standingSince());
    }

    public function testAnIssueReopenedAfterItsAlertEndedStandsSinceItWasFoundAgain(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        self::assertTrue($this->alerts()->end($this->alerts()->standingOldestFirst()[0]));
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:40:00+00:00'));

        self::assertSame(['2026-10-28T11:40:00+00:00'], $this->standingSince());
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('linesWithoutAnAlert')]
    public function testALineThatNamesNoReadableIssueOfAWatchedProjectShowsNoAlert(array $fields): void
    {
        $this->ledger->recordAdvisoryBlocker($fields);

        self::assertSame([], $this->alerts()->standingOldestFirst());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function linesWithoutAnAlert(): iterable
    {
        yield 'no project' => [['issue' => 5]];
        yield 'no issue' => [['project' => 'alpha']];
        yield 'an issue that is no number' => [['project' => 'alpha', 'issue' => '5']];
        yield 'a project that is watched no more, so no look would ever end its alert' => [['project' => 'gone', 'issue' => 5]];
    }

    public function testARefusedEndIsLoggedAndTheAlertStands(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->ledger->failNextAppend();

        self::assertFalse($this->alerts()->end($this->alerts()->standingOldestFirst()[0]));

        self::assertCount(1, $this->alerts()->standingOldestFirst());
        self::assertSame([['error', 'Could not record that the alert of advisory blocker #{issue} of {project} ended, so the next look tries it again.']], array_map(static fn (mixed $line): array => is_array($line) ? [$line[0] ?? null, $line[1] ?? null] : [], $this->log->cleanLogs()));
    }

    public function testAnEndedAlertIsRecordedWithItsProjectAndIssue(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));

        self::assertTrue($this->alerts()->end($this->alerts()->standingOldestFirst()[0]));

        self::assertSame('{"project":"alpha","issue":5}', $this->ledger->newestOfKind(LedgerEventKind::AdvisoryBlockerClosed)?->event->payload);
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
        $this->log = new BufferingLogger();
    }

    /**
     * @return list<string>
     */
    private function standingSince(): array
    {
        return array_map(static fn (AdvisoryAlert $alert): string => $alert->since->format(DATE_ATOM), $this->alerts()->standingOldestFirst());
    }

    private function alerts(): LedgerAdvisoryAlerts
    {
        return new LedgerAdvisoryAlerts($this->ledger, new WatchedRepositories(['alpha' => ['github' => 'acme/widget'], 'beta' => ['github' => 'acme/gadget']]), $this->log);
    }
}
