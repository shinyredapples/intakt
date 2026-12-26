<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\Infrastructure;

use Intakt\Core\HandBack\Domain\GatesCacheKey;
use Intakt\Core\HandBack\Domain\GatesCacheOrigin;
use Intakt\Core\HandBack\Infrastructure\DependencySnapshotLinks;
use Intakt\Core\HandBack\Infrastructure\DependencySnapshotPins;
use Intakt\Core\HandBack\Infrastructure\GatesCacheLease;
use Intakt\Core\HandBack\Infrastructure\GatesCaches;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

#[CoversClass(GatesCaches::class)]
#[CoversClass(GatesCacheLease::class)]
#[CoversClass(GatesCacheOrigin::class)]
#[UsesClass(GatesCacheKey::class)]
#[UsesClass(DependencySnapshotPins::class)]
#[UsesClass(DependencySnapshotLinks::class)]
final class GatesCachesTest extends TestCase
{
    private const string PROJECT = '/mirrors/sample.git';

    private string $folder;

    private MockClock $clock;

    public function testASecondHeadOfMainUnderTheSameKeySavesANewerEntry(): void
    {
        $this->save('first');
        $this->clock->sleep(60);
        $this->save('second');

        self::assertSame(['first', 'second'], $this->commitsOf(self::PROJECT));
        self::assertStringEqualsFile($this->entriesOf(self::PROJECT)[1].'/cache/results', "second\n");
    }

    public function testAnEntryRecordsItsKeyMainsHeadAndWhenItWasSavedInUtc(): void
    {
        $this->clock = new MockClock('2026-11-20 12:30:00.250000', 'Europe/Berlin');

        $this->save('first');

        $entry = $this->entriesOf(self::PROJECT)[0];
        self::assertSame('20261120T113000.250000Z-'.$this->key()->value, basename($entry));
        self::assertSame("{\"commit\":\"first\",\"saved_at\":\"2026-11-20T11:30:00.250000Z\"}\n", new Filesystem()->readFile($entry.'/entry.json'));
    }

    public function testOnlyTheNewestEntriesOfAProjectStayAndAnotherProjectsAreLeftAlone(): void
    {
        $this->save('other', '/mirrors/other.git');

        foreach (['one', 'two', 'three', 'four', 'five'] as $commit) {
            $this->clock->sleep(60);
            $this->save($commit);
        }

        self::assertSame(['three', 'four', 'five'], $this->commitsOf(self::PROJECT));
        self::assertSame(['other'], $this->commitsOf('/mirrors/other.git'));
        self::assertDirectoryDoesNotExist($this->store().'/'.GatesCaches::OUTGOING);
    }

    public function testAnEntrySavedAfterTheClockWasSetBackStays(): void
    {
        foreach (['one', 'two', 'three'] as $commit) {
            $this->clock->sleep(60);
            $this->save($commit);
        }

        $this->clock->modify('-1 day');
        $this->save('after the clock');

        self::assertSame(['after the clock', 'two', 'three'], $this->commitsOf(self::PROJECT));
    }

    public function testAPublicationThatFailsLeavesNoEntryAndTheNextSaveWorks(): void
    {
        $this->save('first');
        $name = basename($this->entriesOf(self::PROJECT)[0]);
        new Filesystem()->remove($this->entriesOf(self::PROJECT)[0]);
        // A file under the entry's name, because a rename of a folder onto it fails.
        new Filesystem()->dumpFile($this->projectFolder(self::PROJECT).'/'.$name, "in the way\n");

        try {
            $this->save('second');
            self::fail('The save did not fail.');
        } catch (IOException $failure) {
            self::assertStringContainsString('could not be moved', $failure->getMessage());
        }

        new Filesystem()->remove($this->projectFolder(self::PROJECT).'/'.$name);
        self::assertSame([], $this->commitsOf(self::PROJECT));
        $this->save('third');
        self::assertSame(['third'], $this->commitsOf(self::PROJECT));
        self::assertDirectoryDoesNotExist($this->store().'/'.GatesCaches::INCOMING);
    }

    public function testWhatAnInterruptedSaveOrRemovalLeftIsGoneAfterTheNextSave(): void
    {
        new Filesystem()->dumpFile($this->store().'/'.GatesCaches::INCOMING.'/cache/stale', "half\n");
        new Filesystem()->dumpFile($this->store().'/'.GatesCaches::OUTGOING.'/cache/stale', "half\n");

        $this->save('first');

        self::assertFileDoesNotExist($this->entriesOf(self::PROJECT)[0].'/cache/stale');
        self::assertDirectoryDoesNotExist($this->store().'/'.GatesCaches::INCOMING);
        self::assertDirectoryDoesNotExist($this->store().'/'.GatesCaches::OUTGOING);
    }

    public function testACacheWithALinkOutOfItIsNotSaved(): void
    {
        new Filesystem()->dumpFile($this->folder.'/secret', "outside\n");
        new Filesystem()->symlink($this->folder.'/secret', $this->folder.'/run/link');

        try {
            $this->save('first');
            self::fail('The save did not fail.');
        } catch (IOException) {
        }

        self::assertSame([], $this->commitsOf(self::PROJECT));
    }

    public function testALeaseTakesTheNewestEntryOfItsKeyAlsoWhenAnotherKeyHasANewerOne(): void
    {
        $this->save('older', key: $this->key());
        $this->clock->sleep(60);
        $this->save('newer', key: $this->key());
        $this->clock->sleep(60);
        $this->save('newest', key: $this->anotherKey());

        $lease = $this->caches()->leaseOfTheKeyOrTheNewest(self::PROJECT, $this->key());

        self::assertSame('newer', $lease?->commit);
        self::assertStringEqualsFile($lease->folder.'/results', "newer\n");
    }

    public function testAKeyWithoutAnEntryFallsBackToTheProjectsNewestEntry(): void
    {
        $this->save('older');
        $this->clock->sleep(60);
        $this->save('newer');

        self::assertSame('newer', $this->caches()->leaseOfTheKeyOrTheNewest(self::PROJECT, $this->anotherKey())?->commit);
    }

    public function testALeaseOfTheKeyAloneTakesNoEntryOfAnotherKey(): void
    {
        $this->save('first');

        self::assertNull($this->caches()->leaseOfTheKey(self::PROJECT, $this->anotherKey()));
        self::assertSame('first', $this->caches()->leaseOfTheKey(self::PROJECT, $this->key())?->commit);
    }

    public function testAProjectWithoutAnEntryLeasesNothingAlsoWhenAnotherProjectHasOne(): void
    {
        self::assertNull($this->caches()->leaseOfTheKeyOrTheNewest(self::PROJECT, $this->key()));

        $this->save('other', '/mirrors/other.git');

        self::assertNull($this->caches()->leaseOfTheKeyOrTheNewest(self::PROJECT, $this->key()));
    }

    public function testALeasedEntryStaysPastTheCountAndGoesWithTheFirstSaveAfterItsRelease(): void
    {
        $this->save('leased');
        $lease = $this->caches()->leaseOfTheKey(self::PROJECT, $this->key());
        self::assertNotNull($lease);

        $this->saveOneMinuteApart('one', 'two', 'three', 'four');

        self::assertSame(['leased', 'two', 'three', 'four'], $this->commitsOf(self::PROJECT));
        self::assertStringEqualsFile($lease->folder.'/results', "leased\n");

        $lease->release();
        $this->saveOneMinuteApart('five');

        self::assertSame(['three', 'four', 'five'], $this->commitsOf(self::PROJECT));
        self::assertDirectoryDoesNotExist($this->projectFolder(self::PROJECT).'/.pins/'.basename(dirname($lease->folder)));
    }

    public function testAnEntryLeasedTwiceStaysUntilBothLeasesAreReleased(): void
    {
        $this->save('leased');
        $first = $this->caches()->leaseOfTheKey(self::PROJECT, $this->key());
        $second = $this->caches()->leaseOfTheKey(self::PROJECT, $this->key());
        self::assertNotNull($first);
        self::assertNotNull($second);

        $first->release();
        $this->saveOneMinuteApart('one', 'two', 'three');

        self::assertSame(['leased', 'one', 'two', 'three'], $this->commitsOf(self::PROJECT));
        $second->release();
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function agesOfAnEntry(): iterable
    {
        yield 'one second before the minute' => ['+59 seconds', 0];
        yield 'the whole minute' => ['+60 seconds', 1];
        yield 'two hours' => ['+2 hours', 120];
        yield 'a clock set back' => ['-1 hour', 0];
    }

    #[DataProvider('agesOfAnEntry')]
    public function testALeaseNamesTheAgeOfItsEntryInWholeMinutes(string $later, int $minutes): void
    {
        $this->save('first');
        $this->clock->modify($later);

        self::assertSame($minutes, $this->caches()->leaseOfTheKey(self::PROJECT, $this->key())?->ageInMinutes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function damagedRecords(): iterable
    {
        yield 'no JSON' => ['{'];
        yield 'no commit' => ['{"saved_at":"2026-11-20T10:00:00.000000Z"}'];
        yield 'no save time' => ['{"commit":"first"}'];
        yield 'a save time that is none' => ['{"commit":"first","saved_at":"yesterday"}'];
    }

    #[DataProvider('damagedRecords')]
    public function testAnEntryWithADamagedRecordIsNotLeased(string $record): void
    {
        $this->save('first');
        new Filesystem()->dumpFile($this->entriesOf(self::PROJECT)[0].'/entry.json', $record);

        $this->expectException(IOException::class);
        $this->expectExceptionMessageMatches('/is damaged/');

        (void) $this->caches()->leaseOfTheKey(self::PROJECT, $this->key());
    }

    public function testAnEntryWithoutItsCacheFolderIsNotLeasedBecauseTheEngineWouldRefuseTheMount(): void
    {
        $this->save('first');
        new Filesystem()->remove($this->entriesOf(self::PROJECT)[0].'/cache');

        $this->expectException(IOException::class);
        $this->expectExceptionMessageMatches('/is damaged/');

        (void) $this->caches()->leaseOfTheKey(self::PROJECT, $this->key());
    }

    public function testTheStoreIsCurrentWithTheCommitItsNewestEntryCameFrom(): void
    {
        self::assertFalse($this->caches()->areCurrentWith(self::PROJECT, 'older'));

        $this->save('older');
        $this->saveOneMinuteApart('newer');

        self::assertTrue($this->caches()->areCurrentWith(self::PROJECT, 'newer'));
        self::assertFalse($this->caches()->areCurrentWith(self::PROJECT, 'older'));
        self::assertFalse($this->caches()->areCurrentWith('/mirrors/other.git', 'newer'));
    }

    #[DataProvider('damagedRecords')]
    public function testADamagedNewestEntryLeavesTheStoreBehindMain(string $record): void
    {
        $this->save('first');
        new Filesystem()->dumpFile($this->entriesOf(self::PROJECT)[0].'/entry.json', $record);

        self::assertFalse($this->caches()->areCurrentWith(self::PROJECT, 'first'));
    }

    public function testACommitWhoseCheckEndedCountsAsCurrentUntilTheNextCheckStarts(): void
    {
        $this->caches()->startCheckOf(self::PROJECT);
        self::assertFalse($this->caches()->areCurrentWith(self::PROJECT, 'first'));

        $this->caches()->endCheckOf(self::PROJECT, 'first');
        self::assertTrue($this->caches()->areCurrentWith(self::PROJECT, 'first'));
        self::assertFalse($this->caches()->areCurrentWith(self::PROJECT, 'second'));

        $this->caches()->startCheckOf(self::PROJECT);
        self::assertFalse($this->caches()->areCurrentWith(self::PROJECT, 'first'));
    }

    public function testTheMarkOfAnEndedCheckIsNoEntryAndASaveKeepsIt(): void
    {
        $this->caches()->endCheckOf(self::PROJECT, 'checked');
        self::assertNull($this->caches()->leaseOfTheKeyOrTheNewest(self::PROJECT, $this->key()));

        $this->saveOneMinuteApart('one', 'two', 'three', 'four');

        self::assertSame(['two', 'three', 'four'], $this->commitsOf(self::PROJECT));
        self::assertTrue($this->caches()->areCurrentWith(self::PROJECT, 'checked'));
    }

    // Both reads without a key, because a new key alone would leave them on what the first version saved.
    public function testWhatTheFirstVersionLeftIsNeitherCurrentNorLeased(): void
    {
        $old = $this->store().'/'.hash('sha256', self::PROJECT);
        $entry = $old.'/20261120T090000.000000Z-'.str_repeat('a', 64);
        new Filesystem()->dumpFile($entry.'/cache/tests/durations.json', "{}\n");
        new Filesystem()->dumpFile($entry.'/entry.json', "{\"commit\":\"head\",\"saved_at\":\"2026-11-20T09:00:00.000000Z\"}\n");
        new Filesystem()->dumpFile($old.'/.ended-check', 'head');

        self::assertFalse($this->caches()->areCurrentWith(self::PROJECT, 'head'));
        self::assertNull($this->caches()->leaseOfTheKeyOrTheNewest(self::PROJECT, $this->key()));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-gates-caches-'.bin2hex(random_bytes(6));
        $this->clock = new MockClock('2026-11-20 10:00:00 UTC');
        new Filesystem()->mkdir($this->folder.'/run');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function save(string $commit, string $repository = self::PROJECT, ?GatesCacheKey $key = null): void
    {
        new Filesystem()->dumpFile($this->folder.'/run/results', $commit."\n");
        $this->caches()->save($this->folder.'/run', new GatesCacheOrigin($repository, $commit, $key ?? $this->key()));
    }

    private function saveOneMinuteApart(string ...$commits): void
    {
        foreach ($commits as $commit) {
            $this->clock->sleep(60);
            $this->save($commit);
        }
    }

    /**
     * @return list<string>
     */
    private function commitsOf(string $repository): array
    {
        return array_map(static function (string $entry): string {
            $record = json_decode(new Filesystem()->readFile($entry.'/entry.json'), true);
            self::assertIsArray($record);
            self::assertIsString($record['commit']);

            return $record['commit'];
        }, $this->entriesOf($repository));
    }

    /**
     * @return list<string>
     */
    private function entriesOf(string $repository): array
    {
        $entries = glob($this->projectFolder($repository).'/*');

        return false === $entries ? [] : $entries;
    }

    private function key(): GatesCacheKey
    {
        return GatesCacheKey::of("100644 blob abc\tcomposer.lock\0", '8.5.12');
    }

    private function anotherKey(): GatesCacheKey
    {
        return GatesCacheKey::of("100644 blob def\tcomposer.lock\0", '8.5.12');
    }

    // A new store each time, because the save and the leases come from different processes.
    private function caches(): GatesCaches
    {
        $filesystem = new Filesystem();

        return new GatesCaches($this->store(), new LockFactory(new FlockStore($this->folder.'/locks')), $filesystem, new DependencySnapshotLinks($filesystem), new DependencySnapshotPins($filesystem), $this->clock);
    }

    private function store(): string
    {
        return $this->folder.'/store';
    }

    private function projectFolder(string $repository): string
    {
        return $this->store().'/v2-'.hash('sha256', $repository);
    }
}
