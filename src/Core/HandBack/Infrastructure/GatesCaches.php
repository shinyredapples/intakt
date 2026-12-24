<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Infrastructure;

use DateTimeZone;
use FilesystemIterator;
use Intakt\Core\HandBack\Domain\GatesCacheOrigin;
use SplFileInfo;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

// Only the orchestrator's own process writes here, because a later check is to trust what it holds: a check job fills a folder of its own, which is copied in once the job is gone.
final readonly class GatesCaches
{
    public const string INCOMING = '.incoming';

    public const string OUTGOING = '.outgoing';

    public const string CACHE = 'cache';

    public const string ENTRY = 'entry.json';

    // A few and not one, because the newest entry can come from a check that ended before an analyser wrote its results.
    public const int KEPT = 3;

    private const string STORE_LOCK = 'intakt-gates-caches';

    // The save time first, so the names sort by age.
    private const string NAME = '/\A\d{8}T\d{6}\.\d{6}Z-[0-9a-f]{64}\z/D';

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/gates-caches')]
        private string $directory,
        private LockFactory $locks,
        private Filesystem $filesystem,
        private DependencySnapshotLinks $links,
        private ClockInterface $clock,
    ) {
    }

    // A new entry also under a key the store already holds, because the cache must keep up with main.
    public function save(string $cache, GatesCacheOrigin $origin): void
    {
        $lock = $this->locks->createLock(self::STORE_LOCK, ttl: null);
        $lock->acquire(true);

        try {
            $project = $this->directory.'/'.hash('sha256', $origin->repository);
            $this->filesystem->mkdir($project, 0o700);
            // What an interrupted save or removal left, because nothing else ever reclaims it.
            $this->filesystem->remove([$this->directory.'/'.self::INCOMING, $this->directory.'/'.self::OUTGOING]);
            $this->trimAllBut($this->published($cache, $origin, $project), $project);
        } finally {
            $lock->release();
        }
    }

    // Published by one rename, so no folder under an entry's name ever holds a partial cache.
    private function published(string $cache, GatesCacheOrigin $origin, string $project): string
    {
        $incoming = $this->directory.'/'.self::INCOMING;
        $savedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $name = $savedAt->format('Ymd\THis.u\Z').'-'.$origin->key->value;
        $this->filesystem->mirror($cache, $incoming.'/'.self::CACHE);
        $this->links->keepInside($incoming.'/'.self::CACHE, $cache);
        $this->filesystem->dumpFile($incoming.'/'.self::ENTRY, json_encode(['commit' => $origin->commit, 'saved_at' => $savedAt->format('Y-m-d\TH:i:s.u\Z')], JSON_THROW_ON_ERROR)."\n");
        $this->move($incoming, $project.'/'.$name);

        return $name;
    }

    // The entry just saved always stays, because a clock set back would otherwise make it the oldest.
    private function trimAllBut(string $saved, string $project): void
    {
        $older = array_values(array_diff($this->entriesNewestFirst($project), [$saved]));

        foreach (array_slice($older, self::KEPT - 1) as $name) {
            // Moved from under its name first, so a removal stopped half-way leaves no partial entry.
            $this->move($project.'/'.$name, $this->directory.'/'.self::OUTGOING);
            $this->filesystem->remove($this->directory.'/'.self::OUTGOING);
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

    private function move(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new IOException(sprintf('%s could not be moved to %s in the gates cache store', basename($from), basename($to)), path: $from);
        }
    }
}
