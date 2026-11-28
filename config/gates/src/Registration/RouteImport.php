<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

// Because Symfony resolves an imported resource against the folder of the file that imports it, the import keeps the resource as written until that file is known.
final readonly class RouteImport
{
    // Because only these load another route file; an attribute, directory, service or custom import reads classes or bundles, not config.
    private const array FILE_TYPES = [null, 'yaml', 'php', 'glob'];

    private const array GLOB_CHARACTERS = ['*', '?', '[', '{'];

    public function __construct(public string $resource, public mixed $type)
    {
    }

    /**
     * @param list<string> $repositoryFiles
     *
     * @return list<string>
     */
    public function filesFrom(string $importingFile, array $repositoryFiles): array
    {
        // Skipped, because a bundle resource (@FrameworkBundle/...) and an absolute path lie outside the repository.
        if (!in_array($this->type, self::FILE_TYPES, true) || '' === $this->resource || in_array($this->resource[0], ['@', '/'], true)) {
            return [];
        }

        $path = $this->normalized(dirname($importingFile).'/'.$this->resource);

        if (null === $path) {
            return [];
        }

        if (!array_any(self::GLOB_CHARACTERS, static fn (string $character): bool => str_contains($path, $character))) {
            return in_array($path, $repositoryFiles, true) ? [$path] : [];
        }

        $pattern = $this->patternOf($path);

        return array_values(array_filter($repositoryFiles, static fn (string $file): bool => 1 === preg_match($pattern, $file)));
    }

    // Null when the path climbs above the repository root, because no file there is the repository's to judge.
    private function normalized(string $path): ?string
    {
        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ('..' === $part) {
                if ([] === $parts) {
                    return null;
                }

                array_pop($parts);
            } elseif ('' !== $part && '.' !== $part) {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    // Because Symfony's glob resource matches * and ? inside one folder, ** across folders and {a,b} as alternatives, the pattern reads them the same way.
    private function patternOf(string $glob): string
    {
        $pattern = preg_quote($glob, '#');
        $pattern = strtr($pattern, ['\*\*/' => '(?:.*/)?', '\*\*' => '.*', '\*' => '[^/]*', '\?' => '[^/]', '\[' => '[', '\]' => ']']);
        $pattern = (string) preg_replace_callback('#\\\\\{([^}]*)\\\\\}#', static fn (array $match): string => '(?:'.str_replace(',', '|', $match[1]).')', $pattern);

        return '#\A'.$pattern.'\z#';
    }
}
