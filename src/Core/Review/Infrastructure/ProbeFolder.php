<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Review\Contract\JobProbes;
use SplFileObject;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

// A folder beside a held file, because the engine mounts the folder the job reads its answers from, and the held file's lock tells the sweep whether its job still runs; the tool is a copy in that folder for the same reason as the diff reader. A job without probes gets none(), which mounts, watches and removes nothing.
final readonly class ProbeFolder
{
    public const string MOUNTED_AT = '/input/probes';

    public const string TOOL_FILE = 'run-review-probe.mjs';

    public const string PREFIX = 'probes-';

    // Its content is never read, because only the file's lock tells the sweep that the job using the folder beside it still runs.
    public const string HELD = "held while its review job runs\n";

    private const string SUFFIX = '.d';

    // The script reads its arguments by position, so the login, diff file and diff reader slots stay, empty, in front of the folder.
    private const int SLOTS_BEFORE = 3;

    private function __construct(
        private ?SplFileObject $held,
        private ?JobProbes $probes,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    public static function none(): self
    {
        return new self(null, null);
    }

    // The held file is made only for a job with probes, because a job without them must leave nothing to sweep.
    /**
     * @param Closure(): SplFileObject $held
     *
     * @throws IOException
     */
    public static function for(?JobProbes $probes, Closure $held, string $tool): self
    {
        return $probes instanceof JobProbes ? self::beside($held(), $probes, $tool) : self::none();
    }

    /**
     * @throws IOException
     */
    public static function beside(SplFileObject $held, JobProbes $probes, string $tool): self
    {
        $folder = new self($held, $probes);
        $folder->fill($tool);

        return $folder;
    }

    // With the folder of each probe file among them, because a sweep finds only the held file, and removing a path that does not exist does nothing.
    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public static function withFoldersOf(array $paths): array
    {
        $held = array_filter($paths, static fn (string $path): bool => str_starts_with(basename($path), self::PREFIX));

        return [...$paths, ...array_map(static fn (string $path): string => $path.self::SUFFIX, array_values($held))];
    }

    /**
     * @return list<JobInput>
     */
    public function inputs(): array
    {
        return $this->held instanceof SplFileObject ? [new JobInput($this->answers(), self::MOUNTED_AT)] : [];
    }

    /**
     * @param list<string> $before
     *
     * @return list<string>
     */
    public function lastArguments(array $before): array
    {
        return $this->held instanceof SplFileObject ? [...array_pad($before, self::SLOTS_BEFORE, ''), self::MOUNTED_AT] : $before;
    }

    // From the job's start, because the watcher gives a probe no more seconds than the job has left.
    public function watcher(ReviewProbes $probes, DateTimeImmutable $deadline, ClockInterface $clock): ?JobWatcher
    {
        return $this->probes instanceof JobProbes ? new ProbeRequests($probes, $this->probes, $this->answers(), $deadline, $clock) : null;
    }

    // The folder before the held file, because the sweep finds a review's folder only through its held file, so a removal cut short in between must leave the file, not the folder.
    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return $this->held instanceof SplFileObject ? [$this->answers(), $this->held->getPathname()] : [];
    }

    /**
     * @throws IOException
     */
    private function fill(string $tool): void
    {
        try {
            $this->filesystem->mkdir($this->answers(), 0o700);
            $this->filesystem->copy($tool, $this->answers().'/'.self::TOOL_FILE);
        } catch (IOException $failed) {
            $this->removed();

            throw $failed;
        }
    }

    private function answers(): string
    {
        return $this->held?->getPathname().self::SUFFIX;
    }

    // A failed removal is ignored, because the failed setup is the cause to report, and the sweep removes what stays.
    private function removed(): void
    {
        try {
            $this->filesystem->remove($this->paths());
        } catch (IOException) {
            // Left to the sweep before the next review, because it removes a review's inputs once the job's time limit has passed.
        }
    }
}
