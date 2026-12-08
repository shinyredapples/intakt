<?php

declare(strict_types=1);

namespace Intakt\Gates;

use RuntimeException;

// Since 2.9.0 Rector also hands the paths of its configuration to each parallel worker inside one shell command string, which Linux caps at 128 KiB, so one run takes no more paths than fit there.
final readonly class RectorPathBatches
{
    public const string VARIABLE = 'INTAKT_RECTOR_BATCH';
    // Because Linux refuses a longer argument (MAX_ARG_STRLEN), its closing NUL byte included
    public const int LONGEST_COMMAND = 128 * 1024;
    // Because Linux refuses a longer path (PATH_MAX, its closing NUL byte included)
    public const int LONGEST_PATH = 4 * 1024;
    // Because escapeshellarg() turns each quote of a path into four bytes, and PHPStan's extension also comes as `-d phpstan.turboExtensionPath='<path>'`
    public const int LONGEST_ESCAPED_PATH = 4 * self::LONGEST_PATH + 64;
    // Because the string also names PHP, Rector's script, its configuration and PHPStan's extension twice: five paths, each escaped at its longest, with room for the options and Rector's own changes.
    public const int BYTES_FOR_THE_REST = 5 * self::LONGEST_ESCAPED_PATH + 4 * 1024;

    /**
     * @param list<string> $files
     *
     * @return list<non-empty-list<string>>
     */
    public static function of(string $root, array $files): array
    {
        // Because config/gates/rector.php puts Rector's working directory before each path, and PHP names that directory without symlinks.
        $physical = realpath($root);
        $prefix = (false === $physical ? $root : $physical).'/';
        $batches = [];
        $batch = [];
        $bytes = 0;
        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $added = self::bytesOf($prefix.$file);

            if ([] !== $batch && $bytes + $added > self::LONGEST_COMMAND - self::BYTES_FOR_THE_REST) {
                $batches[] = $batch;
                $batch = [];
                $bytes = 0;
            }

            $batch[] = $file;
            $bytes += $added;
        }

        return [] === $batch ? $batches : [...$batches, $batch];
    }

    // Because Rector clears its whole cache when the configured paths differ from those of the run before, each batch keeps a cache of its own, and because Rector misses a changed configuration that moved, each configuration too.
    public static function cacheDirectory(string $configuration): string
    {
        $batch = getenv(self::VARIABLE);
        $hash = @hash_file('xxh128', $configuration);

        if (false === $hash) {
            throw new RuntimeException('Cannot read '.$configuration);
        }

        return GatesCache::directory().'/rector'.(is_string($batch) && ctype_digit($batch) && (int) $batch > 1 ? '-'.(int) $batch : '').'/'.$hash;
    }

    // Because Rector quotes each path with escapeshellarg(), which adds a space before it here, two quotes and three more bytes for each quote in it; the function itself is not called because it drops bytes by locale.
    private static function bytesOf(string $path): int
    {
        return strlen($path) + 3 + 3 * substr_count($path, "'");
    }
}
