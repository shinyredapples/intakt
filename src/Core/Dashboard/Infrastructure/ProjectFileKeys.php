<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

// Read when the container is built, because the compiled container holds the values until the cache is cleared, so the file as it is now could name a key the values in force never saw.
final readonly class ProjectFileKeys
{
    // Maps whose keys are values (window and model names): their trees keep these keys as written (normalizeKeys(false)).
    private const array KEYS_AS_WRITTEN = [['budget', 'ceilings'], ['budget', 'prices']];

    // Listed under the entry's name attribute, because the projects tree (tiers) and ReviewSizeLimitConfiguration::keyOf() key a project by it.
    private const array KEYED_BY_ENTRY_NAME = ['tiers', 'review_size_limit'];

    // Sections handed to their tree on their own, so the tree keys them by the section's name attribute, not the entry's.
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

    // The way Symfony's array nodes normalize a key: a dash becomes an underscore, unless the key holds an underscore or its underscored spelling is set too.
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

    // Each key under the project its tree files it by, because config/packages/ai.php hands the build, mode, protected files and cleanup trees the section under the entry's key in the file (a list entry's index), without the name attribute the other trees key by.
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
            $entryName = self::nameOf($entry) ?? (string) $key;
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

    private static function nameOf(mixed $entry): ?string
    {
        $name = is_array($entry) ? $entry['name'] ?? null : null;

        return is_string($name) || is_int($name) ? (string) $name : null;
    }
}
