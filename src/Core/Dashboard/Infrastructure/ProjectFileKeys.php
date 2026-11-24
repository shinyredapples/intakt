<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

// Read when the container is built, because the compiled container holds the values until the cache is cleared, so the file as it is now could name a key the values in force never saw.
final readonly class ProjectFileKeys
{
    /**
     * @param array<array-key, mixed> $contents
     * @param list<string>            $above
     *
     * @return list<list<string>>
     */
    public static function of(array $contents, array $above = []): array
    {
        $paths = [];
        foreach ($contents as $key => $value) {
            $path = [...$above, (string) $key];
            $paths[] = $path;
            if (is_array($value) && !array_is_list($value)) {
                $paths = [...$paths, ...self::of($value, $path)];
            }
        }

        return $paths;
    }
}
