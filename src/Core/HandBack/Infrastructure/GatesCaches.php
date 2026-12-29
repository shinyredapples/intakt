<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Infrastructure;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use Intakt\Core\HandBack\Domain\GatesCacheKey;
use Intakt\Core\HandBack\Domain\GatesCacheOrigin;
use NoDiscard;
use SplFileInfo;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

// Only the orchestrator's own process writes here, because a later check trusts what it holds: a check job gets one entry's cache as a read-only bind and fills a folder of its own, and only that of main's check is copied in once the job is gone.
final readonly class GatesCaches
{
    public const string INCOMING = '.incoming';

    public const string OUTGOING = '.outgoing';

    public const string CACHE = 'cache';

    public const string ENTRY = 'entry.json';

    // A few and not one, because a change of the gates gives main another key, and a branch with the earlier gates still starts from the entry of its own.
    public const int KEPT = 3;

    // The commit of main whose check last ended, beside the project's entries, because a check that saved nothing leaves no entry to tell it by.
    private const string ENDED_CHECK = '.ended-check';

    private const string STORE_LOCK = 'intakt-gates-caches';

    // The save time first, so the names sort by age.
    private const string NAME = '/\A\d{8}T\d{6}\.\d{6}Z-[0-9a-f]{64}\z/D';

    private const string SAVED_AT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/gates-caches')]
        private string $directory,
        private LockFactory $locks,
        private Filesystem $filesystem,
        private DependencySnapshotLinks $links,
        private DependencySnapshotPins $pins,
        private ClockInterface $clock,
    ) {
    }

    // A new entry also under a key the store already holds, because the cache must keep up with main.
    public function save(string $cache, GatesCacheOrigin $origin): void
    {
        $lock = $this->locks->createLock(self::STORE_LOCK, ttl: null);
        $lock->acquire(true);

        try {
            $project = $this->projectFolderOf($origin->repository);
            $this->filesystem->mkdir($project, 0o700);
            // What an interrupted save or removal left, because nothing else ever reclaims it.
            $this->filesystem->remove([$this->directory.'/'.self::INCOMING, $this->directory.'/'.self::OUTGOING]);
            $this->pins->removeTheOrphansIn($project);
            $this->trimAllBut($this->published($cache, $origin, $project), $project);
        } finally {
            $lock->release();
        }
    }

    // For a head that saves nothing, so any entry of the project will do: each analyser drops the results its own inputs no longer match.
    #[NoDiscard('the lease pins the entry and must be released')]
    public function leaseOfTheKeyOrTheNewest(string $repository, GatesCacheKey $key): ?GatesCacheLease
    {
        return $this->leaseOfTheKey($repository, $key) ?? $this->leaseOfTheNewest($repository, static fn (): bool => true);
    }

    #[NoDiscard('the lease pins the entry and must be released')]
    public function leaseOfTheKey(string $repository, GatesCacheKey $key): ?GatesCacheLease
    {
        return $this->leaseOfTheNewest($repository, static fn (string $name): bool => str_ends_with($name, '-'.$key->value));
    }

    // Also for a commit whose check ended without a cache to save, because the same commit would only fail to leave one again.
    public function areCurrentWith(string $repository, string $commit): bool
    {
        return $commit === $this->endedCheckOf($repository) || $commit === $this->newestCommitOf($repository);
    }

    // Written before the check too, because a store that takes no write could keep neither its cache nor its end, and the same commit would be checked at every look.
    public function startCheckOf(string $repository): void
    {
        $this->markEndedCheck($repository, '');
    }

    public function endCheckOf(string $repository, string $commit): void
    {
        $this->markEndedCheck($repository, $commit);
    }

    // Under the key's version too, because the newest entry of any key and the mark of an ended check are both read without a key.
    private function projectFolderOf(string $repository): string
    {
        return $this->directory.'/'.GatesCacheKey::VERSION.'-'.hash('sha256', $repository);
    }

    // Published by one rename, so no folder under an entry's name ever holds a partial cache.
    private function published(string $cache, GatesCacheOrigin $origin, string $project): string
    {
        $incoming = $this->directory.'/'.self::INCOMING;
        $savedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $name = $savedAt->format('Ymd\THis.u\Z').'-'.$origin->key->value;
        $this->filesystem->mirror($cache, $incoming.'/'.self::CACHE);
        $this->links->keepInside($incoming.'/'.self::CACHE, $cache);
        $this->filesystem->dumpFile($incoming.'/'.self::ENTRY, json_encode(['commit' => $origin->commit, 'saved_at' => $savedAt->format(self::SAVED_AT)], JSON_THROW_ON_ERROR)."\n");
        $this->move($incoming, $project.'/'.$name);

        return $name;
    }

    // The entry just saved always stays, because a clock set back would otherwise make it the oldest; a leased one stays past the count, because a running check mounts it.
    private function trimAllBut(string $saved, string $project): void
    {
        $older = array_values(array_diff($this->entriesNewestFirst($project), [$saved]));

        foreach (array_slice($older, self::KEPT - 1) as $name) {
            $this->removeUnlessLeased($project, $name);
        }
    }

    /**
     * @return list<string>
     */
    private function entriesNewestFirst(string $project): array
    {
        $names = [];

        foreach (new FilesystemIterator($project, FilesystemIterator::SKIP_DOTS) as $entry) {
            assert($entry instanceof SplFileInfo);

            if (1 === preg_match(self::NAME, $entry->getFilename())) {
                $names[] = $entry->getFilename();
            }
        }

        rsort($names, SORT_STRING);

        return $names;
    }

    // Only with the pin taken exclusively, because a check that still mounts the entry holds it shared.
    private function removeUnlessLeased(string $project, string $name): void
    {
        $pin = $this->pins->of($project, $name);

        if (!$pin->acquire(false)) {
            return;
        }

        try {
            // Moved from under its name first, so a removal stopped half-way leaves no partial entry.
            $this->move($project.'/'.$name, $this->directory.'/'.self::OUTGOING);
            $this->filesystem->remove($this->directory.'/'.self::OUTGOING);
            $this->pins->removeTheFolderOf($project, $name);
        } finally {
            $pin->release();
        }
    }

    private function move(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new IOException(sprintf('%s could not be moved to %s in the gates cache store', basename($from), basename($to)), path: $from);
        }
    }

    /**
     * @param Closure(string): bool $matching
     */
    private function leaseOfTheNewest(string $repository, Closure $matching): ?GatesCacheLease
    {
        $project = $this->projectFolderOf($repository);

        if (!is_dir($project)) {
            return null;
        }

        // The lock a save trims under, so no entry goes between its choice and its pin.
        $lock = $this->locks->createLock(self::STORE_LOCK, ttl: null);
        $lock->acquire(true);

        try {
            $name = array_find($this->entriesNewestFirst($project), $matching);

            return null === $name ? null : $this->pinned($project, $name);
        } finally {
            $lock->release();
        }
    }

    // Read before it is pinned, so a damaged entry leaves no pin behind.
    private function pinned(string $project, string $name): ?GatesCacheLease
    {
        [$commit, $savedAt] = $this->recordOf($project.'/'.$name);
        // Never below zero, because the clock can have been set back since the save.
        $minutes = max(0, intdiv($this->clock->now()->getTimestamp() - $savedAt->getTimestamp(), 60));
        $pin = $this->pins->of($project, $name);

        // Tried without waiting, because only a removal holds a pin exclusively, and that entry is on its way out.
        return $pin->acquireRead(false) ? new GatesCacheLease($project.'/'.$name.'/'.self::CACHE, $commit, $minutes, $pin) : null;
    }

    /**
     * @return array{string, DateTimeImmutable}
     */
    private function recordOf(string $entry): array
    {
        $record = json_decode($this->filesystem->readFile($entry.'/'.self::ENTRY), true);
        $commit = is_array($record) ? $record['commit'] ?? null : null;
        $savedAt = is_array($record) ? $record['saved_at'] ?? null : null;
        $moment = is_string($savedAt) ? DateTimeImmutable::createFromFormat(self::SAVED_AT, $savedAt, new DateTimeZone('UTC')) : false;

        // The folder too, because the engine refuses the whole check job over a mount whose source is missing.
        if (!is_string($commit) || !$moment instanceof DateTimeImmutable || !is_dir($entry.'/'.self::CACHE)) {
            throw new IOException(sprintf('the gates cache entry %s is damaged', basename($entry)), path: $entry);
        }

        return [$commit, $moment];
    }

    private function endedCheckOf(string $repository): ?string
    {
        $mark = $this->projectFolderOf($repository).'/'.self::ENDED_CHECK;

        return is_file($mark) ? $this->filesystem->readFile($mark) : null;
    }

    private function newestCommitOf(string $repository): ?string
    {
        $project = $this->projectFolderOf($repository);

        if (!is_dir($project)) {
            return null;
        }

        // The lock a save trims under, so the entry is not removed between its choice and its reading.
        $lock = $this->locks->createLock(self::STORE_LOCK, ttl: null);
        $lock->acquire(true);

        try {
            $name = array_first($this->entriesNewestFirst($project));

            return null === $name ? null : $this->recordOf($project.'/'.$name)[0];
        } catch (IOException) {
            // Counts as behind main, because no check can start from a damaged entry and a new one takes its place.
            return null;
        } finally {
            $lock->release();
        }
    }

    // Without the store lock, because only one look at main runs at a time and the file is replaced by a rename.
    private function markEndedCheck(string $repository, string $commit): void
    {
        $project = $this->projectFolderOf($repository);
        $this->filesystem->mkdir($project, 0o700);
        $this->filesystem->dumpFile($project.'/'.self::ENDED_CHECK, $commit);
    }
}
