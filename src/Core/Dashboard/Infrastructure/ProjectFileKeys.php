<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

// Read when the container is built, because the compiled container holds the values until the cache is cleared, so the file as it is now could name a key the values in force never saw.
final readonly class ProjectFileKeys
{
    // Maps whose keys are values (project, window and model names): their trees keep these keys as written (normalizeKeys(false)).
    private const array KEYS_AS_WRITTEN = [['projects'], ['budget', 'ceilings'], ['budget', 'prices']];

    /**
     * @param array<array-key, mixed> $contents
     *
     * @return list<list<string>>
     */
    public static function of(array $contents): array
    {
        return self::below($contents, []);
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
            $path = [...$above, $asWritten ? (string) $key : self::normalized((string) $key, $contents)];
            $paths = [...$paths, ...self::withChildren($path, $value)];
            $paths = [...$paths, ...self::aliases($above, $path, $value)];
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

    // The trees key a project entry by its name attribute (useAttributeAsKey('name')), so its keys are listed under that name too: the projects tree reads the entry's own name, the watch tree the watch section's.
    /**
     * @param list<string> $above
     * @param list<string> $path
     *
     * @return list<list<string>>
     */
    private static function aliases(array $above, array $path, mixed $value): array
    {
        $name = self::nameOf($value);
        if (null === $name) {
            return [];
        }
        if (['projects'] === $above) {
            return self::withChildren(['projects', $name], $value);
        }
        if (2 === count($above) && 'projects' === $above[0] && 'watch' === $path[2]) {
            return self::withChildren(['projects', $name, 'watch'], $value);
        }

        return [];
    }

    private static function nameOf(mixed $entry): ?string
    {
        $name = is_array($entry) ? $entry['name'] ?? null : null;

        return is_string($name) || is_int($name) ? (string) $name : null;
    }
}
