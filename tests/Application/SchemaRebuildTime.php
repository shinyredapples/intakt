<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Closure;

final readonly class SchemaRebuildTime
{
    public const string FILE_VARIABLE = 'INTAKT_SCHEMA_REBUILD_TIME';

    /**
     * @param resource $diagnostics
     */
    public function __construct(private string $file, private mixed $diagnostics = STDERR)
    {
    }

    // The bootstrap calls this before any test, so the process that reports is the PHPUnit run itself and an isolated test, which inherits the environment, only adds to the file; the file is created by the first rebuild, so a run without one prints nothing.
    public static function ofThisRun(): self
    {
        $file = getenv(self::FILE_VARIABLE);
        if (false !== $file && '' !== $file) {
            return new self($file);
        }

        $time = new self(sys_get_temp_dir().'/intakt-schema-rebuild-'.bin2hex(random_bytes(8)));
        putenv(self::FILE_VARIABLE.'='.$time->file);
        register_shutdown_function(static function () use ($time): void {
            $time->report(STDERR);
        });

        return $time;
    }

    // A failed rebuild still spent its time, so it is counted too; the time comes from a monotonic counter in nanoseconds, so a wall-clock step cannot skew or negate it.
    /**
     * @param (Closure(): int)|null $nanoseconds
     */
    public function measure(Closure $rebuild, ?Closure $nanoseconds = null): void
    {
        $nanoseconds ??= static fn (): int => hrtime(true);
        $start = $nanoseconds();

        try {
            $rebuild();
        } finally {
            $microseconds = intdiv($nanoseconds() - $start, 1000);
            if (false === @file_put_contents($this->file, $microseconds.PHP_EOL, FILE_APPEND | LOCK_EX)) {
                fwrite($this->diagnostics, sprintf('Schema rebuild time could not be recorded in %s.%s', $this->file, PHP_EOL));
            }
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
}
