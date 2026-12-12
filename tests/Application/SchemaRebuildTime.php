<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Closure;
use Psr\Clock\ClockInterface;
use RuntimeException;

final readonly class SchemaRebuildTime
{
    public const string FILE_VARIABLE = 'INTAKT_SCHEMA_REBUILD_TIME';

    public function __construct(private string $file)
    {
    }

    // A file named in the environment, because the kernel is rebooted between tests, static state is refused and an isolated test runs in its own process; the run's first rebuild creates it and reports when the process ends, after PHPUnit's summary.
    public static function ofThisRun(): self
    {
        $file = getenv(self::FILE_VARIABLE);
        if (false !== $file && '' !== $file) {
            return new self($file);
        }

        $time = self::startRun();
        register_shutdown_function(static function () use ($time): void {
            $time->report(STDERR);
        });

        return $time;
    }

    // A failed rebuild still spent its time, so it is counted too.
    public function measure(Closure $rebuild, ClockInterface $clock): void
    {
        $start = $clock->now();

        try {
            $rebuild();
        } finally {
            $microseconds = (int) $clock->now()->format('Uu') - (int) $start->format('Uu');
            file_put_contents($this->file, $microseconds.PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }

    // It never throws, because it runs after PHPUnit chose its exit status, which an uncaught failure here would replace.
    /**
     * @param resource $stream
     */
    public function report($stream): void
    {
        if (!is_file($this->file)) {
            return;
        }

        $lines = @file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        @unlink($this->file);
        if (false === $lines) {
            fwrite($stream, sprintf('Schema rebuild time could not be read from %s.%s', $this->file, PHP_EOL));

            return;
        }

        $seconds = array_sum(array_map(intval(...), $lines)) / 1_000_000;
        fwrite($stream, sprintf('Schema rebuild time in EmptyDatabase::rowsIn(): %.3f s over %d rebuilds.%s', $seconds, count($lines), PHP_EOL));
    }

    private static function startRun(): self
    {
        $file = tempnam(sys_get_temp_dir(), 'intakt-schema-rebuild-');
        if (false === $file) {
            throw new RuntimeException('The schema rebuild time file could not be created.');
        }

        putenv(self::FILE_VARIABLE.'='.$file);

        return new self($file);
    }
}
