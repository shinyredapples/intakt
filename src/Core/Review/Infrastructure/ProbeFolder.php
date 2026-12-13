<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Review\Contract\JobProbes;
use SplFileObject;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

// A folder beside a held file, because the engine mounts the folder the job reads its answers from, and the held file's lock tells the sweep whether its job still runs; the tool is a copy in that folder for the same reason as the diff reader.
final readonly class ProbeFolder
{
    public const string MOUNTED_AT = '/input/probes';

    public const string TOOL_FILE = 'run-review-probe.mjs';

    public const string PREFIX = 'probes-';

    // Its content is never read, because only the file's lock tells the sweep that the job using the folder beside it still runs.
    public const string HELD = "held while its review job runs\n";

    private const string SUFFIX = '.d';

    private function __construct(
        private SplFileObject $held,
        private JobProbes $probes,
    ) {
    }

    /**
     * @throws IOException
     */
    public static function beside(SplFileObject $held, JobProbes $probes, string $tool, Filesystem $filesystem): self
    {
        $folder = new self($held, $probes);

        try {
            $filesystem->mkdir($folder->answers(), 0o700);
            $filesystem->copy($tool, $folder->answers().'/'.self::TOOL_FILE);
        } catch (IOException $failed) {
            $folder->removeWith($filesystem);

            throw $failed;
        }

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

    public function input(): JobInput
    {
        return new JobInput($this->answers(), self::MOUNTED_AT);
    }

    // From the job's start, because the watcher gives a probe no more seconds than the job has left.
    public function watcher(ReviewProbes $probes, DateTimeImmutable $deadline, ClockInterface $clock): ProbeRequests
    {
        return new ProbeRequests($probes, $this->probes, $this->answers(), $deadline, $clock);
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return [$this->held->getPathname(), $this->answers()];
    }

    private function answers(): string
    {
        return $this->held->getPathname().self::SUFFIX;
    }

    // A failed removal is ignored, because the failed setup is the cause to report, and the sweep removes what stays.
    private function removeWith(Filesystem $filesystem): void
    {
        try {
            $filesystem->remove($this->paths());
        } catch (IOException) {
            // Left to the sweep before the next review, because it removes a review's inputs once the job's time limit has passed.
        }
    }
}
