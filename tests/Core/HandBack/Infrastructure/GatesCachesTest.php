<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\Infrastructure;

use Intakt\Core\HandBack\Domain\GatesCacheKey;
use Intakt\Core\HandBack\Domain\GatesCacheOrigin;
use Intakt\Core\HandBack\Infrastructure\DependencySnapshotLinks;
use Intakt\Core\HandBack\Infrastructure\GatesCaches;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

#[CoversClass(GatesCaches::class)]
#[CoversClass(GatesCacheOrigin::class)]
#[UsesClass(GatesCacheKey::class)]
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

    private function save(string $commit, string $repository = self::PROJECT): void
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->folder.'/run/results', $commit."\n");
        $caches = new GatesCaches($this->store(), new LockFactory(new FlockStore($this->folder.'/locks')), $filesystem, new DependencySnapshotLinks($filesystem), $this->clock);
        $caches->save($this->folder.'/run', new GatesCacheOrigin($repository, $commit, $this->key()));
    }

    private function key(): GatesCacheKey
    {
        return GatesCacheKey::of("100644 blob abc\tcomposer.lock\0", '8.5.12');
    }

    private function store(): string
    {
        return $this->folder.'/store';
    }

    private function projectFolder(string $repository): string
    {
        return $this->store().'/'.hash('sha256', $repository);
    }

    /**
     * @return list<string>
     */
    private function entriesOf(string $repository): array
    {
        $entries = glob($this->projectFolder($repository).'/*');

        return false === $entries ? [] : $entries;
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
}
