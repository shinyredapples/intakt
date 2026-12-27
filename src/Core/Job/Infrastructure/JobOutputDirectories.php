<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use DirectoryIterator;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Job\Contract\JobOutputRefused;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use UnexpectedValueException;

// One directory per job, readable by the orchestrator's user only and mounted into that job alone, so no other job can read it.
final readonly class JobOutputDirectories
{
    // Bounded before anything is read, because a job's memory limit does not cover what it writes to the host and the orchestrator holds the output in memory.
    public const int MAX_BYTES = 16 * 1024 * 1024;
    public const int MAX_FILES = 1000;

    private const int FILE_TYPE = 0o170000;

    private const int REGULAR_FILE = 0o100000;

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/jobs')]
        private string $root,
    ) {
    }

    // A directory left by a crashed run of the same id is removed first, so the job starts empty.
    public function prepare(JobId $job): string
    {
        $directory = $this->of($job);
        $this->remove($job);
        $filesystem = new Filesystem();
        $filesystem->mkdir($directory, 0o700);
        $filesystem->chmod($directory, 0o700);

        return $directory;
    }

    // The optional file is read after all others, because a folder lists its entries in any order and that file must never take the room of one the result needs.
    public function read(string $directory, ?string $optional = null): JobOutput
    {
        [$needed, $last] = $this->listed($directory, $optional);
        $files = $this->contentsOfAll($needed);

        if (!$last instanceof SplFileInfo) {
            return $this->outputOf($files);
        }

        // Checked before the room for it, because a link or a folder the job put there refuses the output also when no entry is left for the file.
        $this->refuseUnlessPlain($last);
        $left = self::MAX_BYTES - array_sum(array_map(strlen(...), $files));
        $contents = count($files) < self::MAX_FILES ? $this->contentsWithin($last, $left) : null;

        if (null === $contents) {
            return $this->outputOf($files)->leavingOut($last->getFilename());
        }

        $files[$last->getFilename()] = $contents;

        return $this->outputOf($files);
    }

    public function remove(JobId $job): void
    {
        $directory = $this->of($job);
        $this->makeRemovable($directory);
        new Filesystem()->remove($directory);
    }

    /**
     * @return list<JobId>
     */
    public function leftOver(): array
    {
        $names = is_dir($this->root) ? scandir($this->root) : [];

        return array_values(array_map(
            static fn (string $name): JobId => new JobId($name),
            array_filter(false === $names ? [] : $names, JobId::isValid(...)),
        ));
    }

    private function of(JobId $job): string
    {
        return $this->root.'/'.$job->value;
    }

    // Each entry as an object of its own, because the iterator is its own entry and moves on.
    /**
     * @return array{list<SplFileInfo>, SplFileInfo|null}
     */
    private function listed(string $directory, ?string $optional): array
    {
        $needed = [];
        $last = null;

        foreach ($this->entriesIn($directory) as $entry) {
            if ($entry->isDot()) {
                continue;
            }

            if ($optional === $entry->getFilename()) {
                $last = $entry->getFileInfo();

                continue;
            }

            if (self::MAX_FILES === count($needed)) {
                throw JobOutputRefused::tooMany(self::MAX_FILES);
            }

            $needed[] = $entry->getFileInfo();
        }

        return [$needed, $last];
    }

    private function entriesIn(string $directory): DirectoryIterator
    {
        try {
            return new DirectoryIterator($directory);
        } catch (UnexpectedValueException) {
            throw JobOutputRefused::unlisted();
        }
    }

    /**
     * @param list<SplFileInfo> $entries
     *
     * @return array<array-key, string>
     */
    private function contentsOfAll(array $entries): array
    {
        $files = [];
        $left = self::MAX_BYTES;

        foreach ($entries as $entry) {
            $contents = $this->contentsWithin($entry, $left) ?? throw JobOutputRefused::tooLarge($entry->getFilename(), self::MAX_BYTES);
            $left -= strlen($contents);
            $files[$entry->getFilename()] = $contents;
        }

        return $files;
    }

    /**
     * @param array<array-key, string> $files
     */
    private function outputOf(array $files): JobOutput
    {
        ksort($files, SORT_STRING);

        // A name of digits became an integer key, so each name is turned back into text.
        return new JobOutput(...array_map(static fn (string $name, string $contents): JobOutputFile => new JobOutputFile($name, $contents), array_map(strval(...), array_keys($files)), $files));
    }

    // The job wrote this directory, so a link could point the orchestrator at a file of its own.
    private function refuseUnlessPlain(SplFileInfo $entry): void
    {
        if ($entry->isLink() || !$entry->isFile()) {
            throw JobOutputRefused::notAPlainFile($entry->getFilename());
        }
    }

    // Null for a file that does not fit, because the caller decides whether that refuses the output; the length is checked again after the read, because a running job's file can grow after its size was read.
    private function contentsWithin(SplFileInfo $entry, int $left): ?string
    {
        if ($this->sizeOf($entry) > $left) {
            return null;
        }

        $contents = $this->contentsOf($entry, $left);

        return strlen($contents) > $left ? null : $contents;
    }

    private function sizeOf(SplFileInfo $entry): int
    {
        $this->refuseUnlessPlain($entry);

        return $entry->getSize();
    }

    // Opened without waiting ('n') and read only when the opened file is the one the path names after the open, at most one byte past what is left, because a running job can put a link, a pipe or a growing file in the path's place after any check by its path.
    private function contentsOf(SplFileInfo $entry, int $left): string
    {
        $path = $entry->getPathname();
        set_error_handler(static fn (): bool => true);

        try {
            $handle = fopen($path, 'rbn');
        } finally {
            restore_error_handler();
        }

        if (false === $handle) {
            throw JobOutputRefused::unreadable($entry->getFilename());
        }

        try {
            return $this->checkedContentsOf($handle, $entry, $left);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     */
    private function checkedContentsOf($handle, SplFileInfo $entry, int $left): string
    {
        $path = $entry->getPathname();
        $name = $entry->getFilename();
        clearstatcache(true, $path);
        // The job can rename the file away after the open, and the orchestrator's error handler would turn that warning into an error that ends the job's run.
        set_error_handler(static fn (): bool => true);

        try {
            $opened = fstat($handle);
            $named = lstat($path);
        } finally {
            restore_error_handler();
        }

        if (false === $opened || false === $named || !$this->isRegular($opened) || !$this->isRegular($named) || $opened['dev'] !== $named['dev'] || $opened['ino'] !== $named['ino']) {
            throw JobOutputRefused::notAPlainFile($name);
        }

        $contents = stream_get_contents($handle, $left + 1);

        return false === $contents ? throw JobOutputRefused::unreadable($name) : $contents;
    }

    /**
     * @param array<int|string, int> $stat
     */
    private function isRegular(array $stat): bool
    {
        return self::REGULAR_FILE === ($stat['mode'] & self::FILE_TYPE);
    }

    // A job can leave a folder without any permission, which would stop its own cleanup and every later sweep; chmod follows a link, so a link it left is never touched.
    private function makeRemovable(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            return;
        }

        try {
            new Filesystem()->chmod($path, 0o700);
        } catch (IOException) {
            // Not the orchestrator's own folder, so nothing can be restored here and the removal reports it.
            return;
        }

        foreach (new DirectoryIterator($path) as $child) {
            if (!$child->isDot()) {
                $this->makeRemovable($child->getPathname());
            }
        }
    }
}
