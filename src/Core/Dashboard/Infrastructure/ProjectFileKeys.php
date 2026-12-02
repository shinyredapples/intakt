<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

// At container build, because the file may since name new keys.
final readonly class ProjectFileKeys
{
    // Keys that are values, so their trees keep them as written.
    private const array KEYS_AS_WRITTEN = [['budget', 'ceilings'], ['budget', 'prices']];

    // Under the entry's name, since these trees key by it.
    private const array KEYED_BY_ENTRY_NAME = ['tiers', 'review_size_limit'];

    // Handed to their tree alone, so keyed by their own name.
    private const array KEYED_BY_SECTION_NAME = ['watch', 'review', 'review_job'];

    /**
     * @param array<array-key, mixed> $contents
     *
     * @return list<list<string>>
     */
    public static function of(array $contents): array
    {
        $paths = [];
        foreach ($contents as $key => $value) {
            $name = self::normalized((string) $key, $contents);
            if ('projects' === $name && is_array($value)) {
                $paths = [...$paths, ['projects'], ...self::projects($value)];

                continue;
            }
            $paths = [...$paths, ...self::withChildren([$name], $value)];
        }

        return $paths;
    }

    // For the container, since it reads `%a%` as a parameter.
    /**
     * @param array<array-key, mixed> $contents
     *
     * @return list<list<string>>
     */
    public static function escaped(array $contents): array
    {
        return array_map(static fn (array $path): array => array_map(static fn (string $key): string => str_replace('%', '%%', $key), $path), self::of($contents));
    }

    // As Symfony's array nodes do, so a dash becomes `_` where the trees make it one.
    /**
     * @param array<array-key, mixed> $siblings
     */
    private static function normalized(string $key, array $siblings): string
    {
        $underscored = str_replace('-', '_', $key);
        if (!str_contains($key, '-') || str_contains($key, '_') || array_key_exists($underscored, $siblings)) {
            return $key;
        }

        return $underscored;
    }

    // Under each tree's key, since ai.php hands some trees the entry's key.
    /**
     * @param array<array-key, mixed> $projects
     *
     * @return list<list<string>>
     */
    private static function projects(array $projects): array
    {
        $paths = [];
        foreach ($projects as $key => $entry) {
            if (!is_array($entry)) {
                $paths[] = ['projects', (string) $key];

                continue;
            }
            $paths[] = ['projects', (string) $key];
            $entryName = self::entryName($entry, (string) $key);
            foreach ($entry as $setting => $value) {
                $setting = self::normalized((string) $setting, $entry);
                $project = match (true) {
                    in_array($setting, self::KEYED_BY_ENTRY_NAME, true) => $entryName,
                    in_array($setting, self::KEYED_BY_SECTION_NAME, true) => self::nameOf($value) ?? (string) $key,
                    default => (string) $key,
                };
                $paths = [...$paths, ...self::withChildren(['projects', $project, $setting], $value)];
            }
        }

        return $paths;
    }

    /**
     * @param list<string> $path
     *
     * @return list<list<string>>
     */
    private static function withChildren(array $path, mixed $value): array
    {
        if (is_array($value) && !array_is_list($value)) {
            return [$path, ...self::below($value, $path)];
        }

        return [$path];
    }

    /**
     * @param array<array-key, mixed> $contents
     * @param list<string>            $above
     *
     * @return list<list<string>>
     */
    private static function below(array $contents, array $above): array
    {
        $asWritten = in_array($above, self::KEYS_AS_WRITTEN, true);
        $paths = [];
        foreach ($contents as $key => $value) {
            $paths = [...$paths, ...self::withChildren([...$above, $asWritten ? (string) $key : self::normalized((string) $key, $contents)], $value)];
        }

        return $paths;
    }

    // As ReviewSizeLimitConfiguration::keyOf(), since this module may not call it.
    /**
     * @param array<array-key, mixed> $entry
     */
    private static function entryName(array $entry, string $key): string
    {
        $name = $entry['name'] ?? null;

        return is_bool($name) || is_float($name) ? var_export(is_bool($name) ? (int) $name : $name, true) : self::nameOf($entry) ?? $key;
    }

    private static function nameOf(mixed $entry): ?string
    {
        $name = is_array($entry) ? $entry['name'] ?? null : null;

        return is_string($name) || is_int($name) ? (string) $name : null;
    }
}
