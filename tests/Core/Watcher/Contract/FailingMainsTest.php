<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Watcher\Contract\FailingMain;
use Intakt\Core\Watcher\Contract\FailingMains;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FailingMains::class)]
#[CoversClass(FailingMain::class)]
#[UsesClass(PayloadFields::class)]
final class FailingMainsTest extends TestCase
{
    private DashboardLedger $ledger;

    public function testAMainThatFailsToBootIsOneItemOfItsProject(): void
    {
        $this->ledger->failMainBoot('alpha', 'No status.');
        $this->ledger->failMainBoot('alpha', 'Still no status.');

        $mains = $this->failing();

        self::assertCount(1, $mains);
        self::assertSame(['alpha', 'Still no status.'], [$mains[0]->project, $mains[0]->reason]);
    }

    public function testALaterBootedMainOfTheSameProjectClearsTheItem(): void
    {
        $this->ledger->failMainBoot('alpha', 'No status.');
        $this->ledger->failMainBoot('beta', 'No status.');

        $this->ledger->bootMain('alpha');

        self::assertSame(['beta'], array_map(static fn (FailingMain $main): string => $main->project, $this->failing()));
    }

    public function testABootedResultOfTheSameMainAndToolsDoesNotClearTheItem(): void
    {
        $this->ledger->failMainBoot('alpha', 'No status.');

        $this->ledger->bootMain('alpha', 'a');

        self::assertSame(['alpha'], array_map(static fn (FailingMain $main): string => $main->project, $this->failing()));
    }

    public function testABootedResultOfTheSameMainWithOtherToolsClearsTheItem(): void
    {
        $this->ledger->failMainBoot('alpha', 'No status.');

        $this->ledger->bootMain('alpha', 'a', 'tools-2');

        self::assertSame([], $this->failing());
    }

    public function testALateBootedLineOfAnOlderFailedMainKeepsTheItemOfTheNewerFailingMain(): void
    {
        $this->ledger->failMainBoot('alpha', 'A fails.', 'a');
        $this->ledger->failMainBoot('alpha', 'B fails.', 'b');

        $this->ledger->bootMain('alpha', 'a');

        self::assertSame(['B fails.'], array_map(static fn (FailingMain $main): string => $main->reason, $this->failing()));
    }

    public function testALateBootedLineOfAnOlderBootedMainKeepsTheItemOfTheNewerFailingMain(): void
    {
        $this->ledger->bootMain('alpha', 'a');
        $this->ledger->failMainBoot('alpha', 'B fails.', 'b');

        $this->ledger->bootMain('alpha', 'a');

        self::assertSame(['B fails.'], array_map(static fn (FailingMain $main): string => $main->reason, $this->failing()));
    }

    public function testAFailedMainReadFromTheStoreAfterABootedOneShowsTheItemAgainWithItsReason(): void
    {
        $this->ledger->failMainBoot('alpha', 'A fails.', 'a');
        $this->ledger->bootMain('alpha', 'b');

        $this->ledger->readFailedMainFromStore('alpha', 'a', 'A fails.');

        self::assertSame([['a', 'A fails.']], array_map(static fn (FailingMain $main): array => [$main->main, $main->reason], $this->failing()));
    }

    public function testABootedMainReadFromTheStoreClearsTheItemThoughItsPairWasSeen(): void
    {
        $this->ledger->bootMain('alpha', 'b');
        $this->ledger->failMainBoot('alpha', 'A fails.', 'a');

        $this->ledger->readMainFromStore('alpha', 'b', 'booted');

        self::assertSame([], $this->failing());
    }

    public function testAComputedFailedLineThatWasNotReadFromTheStoreRaisesNoItem(): void
    {
        $this->ledger->bootMain('alpha', 'b');

        $this->ledger->computeFailedMain('alpha', 'a', 'A fails.');

        self::assertSame([], $this->failing());
    }

    public function testAComputedFailedLineMarksItsPairAsSeenSoALaterComputedBootedLineOfThePairDoesNotClearTheItem(): void
    {
        $this->ledger->failMainBoot('alpha', 'B fails.', 'b');
        $this->ledger->computeFailedMain('alpha', 'a', 'A fails.');

        $this->ledger->bootMain('alpha', 'a');

        self::assertSame(['B fails.'], array_map(static fn (FailingMain $main): string => $main->reason, $this->failing()));
    }

    public function testAComputedCrashedLineDoesNotMarkItsPairAsSeenSoTheBootedLineAfterTheBackoffClearsTheItem(): void
    {
        $this->ledger->failMainBoot('alpha', 'B fails.', 'b');
        $this->ledger->computeMain('alpha', 'a', 'crashed');

        $this->ledger->bootMain('alpha', 'a');

        self::assertSame([], $this->failing());
    }

    public function testARefusedDownloadOfMainNeitherRaisesNorClearsAnItem(): void
    {
        $this->ledger->failMainBoot('alpha', 'A fails.', 'a');

        $this->ledger->refuseMainsDownload('alpha', 'b');
        $this->ledger->refuseMainsDownload('beta', 'b');

        self::assertSame(['A fails.'], array_map(static fn (FailingMain $main): string => $main->reason, $this->failing()));
    }

    public function testABootAfterARefusedDownloadOfTheSameMainClearsTheItemOfAnOlderMain(): void
    {
        $this->ledger->failMainBoot('alpha', 'A fails.', 'a');
        $this->ledger->refuseMainsDownload('alpha', 'b');

        $this->ledger->bootMain('alpha', 'b');

        self::assertSame([], $this->failing());
    }

    public function testAFirstTimeoutOfMainNeitherRaisesNorClearsAnItem(): void
    {
        $this->ledger->failMainBoot('alpha', 'A fails.', 'a');

        $this->ledger->timeOutMainOnce('alpha', 'b');
        $this->ledger->timeOutMainOnce('beta', 'b');

        self::assertSame(['A fails.'], array_map(static fn (FailingMain $main): string => $main->reason, $this->failing()));
    }

    public function testABootAfterAFirstTimeoutOfTheSameMainClearsTheItemOfAnOlderMain(): void
    {
        $this->ledger->failMainBoot('alpha', 'A fails.', 'a');
        $this->ledger->timeOutMainOnce('alpha', 'b');

        $this->ledger->bootMain('alpha', 'b');

        self::assertSame([], $this->failing());
    }

    public function testACrashReadFromTheStoreNeitherRaisesNorClearsTheItem(): void
    {
        $this->ledger->failMainBoot('alpha', 'A fails.', 'a');

        $this->ledger->readMainFromStore('alpha', 'b', 'crashed');

        self::assertSame(['A fails.'], array_map(static fn (FailingMain $main): string => $main->reason, $this->failing()));
    }

    public function testALedgerWithoutAMainFailureListsNothing(): void
    {
        $this->ledger->bootMain('alpha');

        self::assertSame([], $this->failing());
    }

    public function testOldMainBootHistoryLeavesTheCurrentBannersOfAShortAndALongLedgerTheSame(): void
    {
        $short = new FailingMains()->in($this->ledgerWithHistoryOf(1)->readInOrder());
        $long = new FailingMains()->in($this->ledgerWithHistoryOf(200)->readInOrder());

        self::assertEquals($short, $long);
        self::assertSame([['alpha', 'a2', 'A still fails.'], ['beta', 'b1', 'B fails.']], array_map(static fn (FailingMain $main): array => [$main->project, $main->main, $main->reason], $long));
    }

    public function testManyProjectsFailingOneAfterAnotherAllKeepTheirBanners(): void
    {
        foreach (range(1, 300) as $number) {
            $this->ledger->failMainBoot('project-'.$number, 'Fails '.$number.'.', 'm');
        }

        self::assertCount(300, $this->failing());
    }

    public function testAProjectThatRecoversAndFailsAgainTakesThePlaceOfItsNewFailure(): void
    {
        $this->ledger->failMainBoot('alpha', 'A fails.', 'a1');
        $this->ledger->failMainBoot('beta', 'B fails.', 'b1');
        $this->ledger->bootMain('alpha', 'a2');
        $this->ledger->failMainBoot('alpha', 'A fails again.', 'a3');

        $mains = $this->failing();

        self::assertSame([['beta', 'B fails.'], ['alpha', 'A fails again.']], array_map(static fn (FailingMain $main): array => [$main->project, $main->reason], $mains));
    }

    public function testALateComputedSuccessOfASeenPairLeavesTheItem(): void
    {
        $this->ledger->bootMain('alpha', 'a');
        $this->ledger->failMainBoot('alpha', 'B fails.', 'b');

        $this->ledger->bootMain('alpha', 'a');

        self::assertSame(['B fails.'], array_map(static fn (FailingMain $main): string => $main->reason, $this->failing()));
    }

    public function testAStoredSuccessOfASeenPairLeavesNoItem(): void
    {
        $this->ledger->bootMain('alpha', 'a');
        $this->ledger->failMainBoot('alpha', 'B fails.', 'b');
        $this->ledger->bootMain('alpha', 'a');

        $this->ledger->readMainFromStore('alpha', 'a', 'booted');

        self::assertSame([], $this->failing());
    }

    public function testAFailureReadFromTheStoreRaisesTheItemWithItsReason(): void
    {
        $this->ledger->bootMain('alpha', 'a');

        $this->ledger->readFailedMainFromStore('alpha', 'a', 'A fails.');

        self::assertSame(['A fails.'], array_map(static fn (FailingMain $main): string => $main->reason, $this->failing()));
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
    }

    /**
     * @return list<FailingMain>
     */
    private function failing(): array
    {
        return new FailingMains()->in($this->ledger->readInOrder());
    }

    // Settled cycles that end booted, with a computed failure and a crash in each, then two projects failing now around a late computed success of an old pair, because every kind of old boot line must leave the banners as they are.
    private function ledgerWithHistoryOf(int $cycles): DashboardLedger
    {
        $ledger = new DashboardLedger();

        for ($cycle = 1; $cycle <= $cycles; ++$cycle) {
            foreach (['alpha', 'beta'] as $project) {
                $ledger->failMainBoot($project, 'Old failure.', 'old-'.$cycle);
                $ledger->computeFailedMain($project, 'old-'.$cycle.'-computed', 'Computed failure.');
                $ledger->computeMain($project, 'old-'.$cycle.'-crash', 'crashed');
                $ledger->bootMain($project, 'old-'.$cycle.'-booted');
                $ledger->readMainFromStore($project, 'old-'.$cycle.'-booted', 'booted');
            }
        }

        $ledger->failMainBoot('alpha', 'A fails.', 'a1');
        $ledger->failMainBoot('beta', 'B fails.', 'b1');
        $ledger->bootMain('alpha', 'old-1-booted');
        $ledger->failMainBoot('alpha', 'A still fails.', 'a2');

        return $ledger;
    }
}
