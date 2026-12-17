<?php

declare(strict_types=1);

namespace Intakt\Core\Job\UseCase\BuildJobImage;

use JsonException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

final readonly class CliManifest
{
    // The one home of the Claude Code and Codex versions, so a Dependabot pull request that bumps them is all a bump takes.
    public const string PATH = __DIR__.'/../../../../../docker/job/cli/package.json';
    private const string PACKAGE = '#\A(?:@[a-z0-9][a-z0-9._-]*/)?[a-z0-9][a-z0-9._-]*\z#';
    private const string EXACT_VERSION = '/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-[0-9A-Za-z.]+)?\z/';
    private const string EXECUTABLE = '/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/';

    /**
     * @return list<string>
     *
     * @throws JobImageNotBuilt
     */
    public static function installArgumentsFrom(string $manifest): array
    {
        $arguments = [];

        foreach (self::pinnedPackages($manifest) as $package => $version) {
            $arguments[] = $package.'@'.$version;
        }

        return $arguments;
    }

    // From the lock beside the manifest, because npm records there which commands each installed package puts on PATH, and only a package's own files name them.
    /**
     * @return list<string>
     *
     * @throws JobImageNotBuilt
     */
    public static function executablesFrom(string $manifest): array
    {
        $packages = self::pinnedPackages($manifest);
        // Trusted as npm wrote it, because only the image build shows what npm installs: a hand-edited lock that locks the pinned version but records other commands passes.
        $lock = dirname($manifest).'/package-lock.json';
        $locked = self::lockedPackages($lock, self::read($lock));
        $executables = [];

        foreach ($packages as $package => $version) {
            $entry = $locked['node_modules/'.$package] ?? null;

            // Because the lock may be older than the manifest, and the commands it records are those of the version it locks.
            if (is_array($entry) && ($entry['version'] ?? null) !== $version) {
                throw JobImageNotBuilt::unusableCliManifest($lock, sprintf('it does not lock %s at %s', $package, $version));
            }

            // Because an npm alias records the package it really installed under name, and its commands are not those of the package the manifest pins.
            if (is_array($entry) && array_key_exists('name', $entry) && $entry['name'] !== $package) {
                throw JobImageNotBuilt::unusableCliManifest($lock, sprintf('it locks another package than %s under its name', $package));
            }

            $executables = [...$executables, ...self::executablesOf($lock, $package, $entry)];
        }

        return $executables;
    }

    /**
     * @return array<string, string>
     */
    private static function pinnedPackages(string $manifest): array
    {
        $pinned = [];

        foreach (self::dependenciesIn($manifest, self::read($manifest)) as $package => $version) {
            $pinned[self::packageName($manifest, $package)] = self::exactVersion($manifest, $package, $version);
        }

        return $pinned;
    }

    private static function read(string $file): string
    {
        try {
            return new Filesystem()->readFile($file);
        } catch (IOException) {
            throw JobImageNotBuilt::unusableCliManifest($file, 'it cannot be read');
        }
    }

    /**
     * @return non-empty-array<mixed>
     */
    private static function dependenciesIn(string $manifest, string $json): array
    {
        $dependencies = self::decoded($manifest, $json)['dependencies'] ?? null;

        return is_array($dependencies) && [] !== $dependencies ? $dependencies : throw JobImageNotBuilt::unusableCliManifest($manifest, 'it names no dependencies');
    }

    /**
     * @return array<mixed>
     */
    private static function decoded(string $file, string $json): array
    {
        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw JobImageNotBuilt::unusableCliManifest($file, 'it is not valid JSON: '.$exception->getMessage());
        }

        return is_array($decoded) ? $decoded : [];
    }

    // Both parts end up in a RUN line, so only an npm package name and an exact version pass: no range, tag, URL or shell word.
    private static function packageName(string $manifest, int|string $package): string
    {
        return is_string($package) && 1 === preg_match(self::PACKAGE, $package) ? $package : throw JobImageNotBuilt::unusableCliManifest($manifest, sprintf('"%s" is not an npm package name', $package));
    }

    private static function exactVersion(string $manifest, string $package, mixed $version): string
    {
        return is_string($version) && 1 === preg_match(self::EXACT_VERSION, $version) ? $version : throw JobImageNotBuilt::unusableCliManifest($manifest, sprintf('%s has no exact version', $package));
    }

    /**
     * @return array<mixed>
     */
    private static function lockedPackages(string $lock, string $json): array
    {
        $packages = self::decoded($lock, $json)['packages'] ?? null;

        return is_array($packages) ? $packages : [];
    }

    // A command name only, because the check compares it with the CLI a tier names, and a path would name a file of the package instead; a name without a file to run would not install a command at all.
    /**
     * @return non-empty-list<string>
     */
    private static function executablesOf(string $lock, string $package, mixed $locked): array
    {
        $bin = is_array($locked) ? $locked['bin'] ?? null : null;
        $entries = is_array($bin) ? $bin : [];
        $valid = array_filter($entries, static fn (mixed $target, int|string $name): bool => is_string($name) && 1 === preg_match(self::EXECUTABLE, $name) && self::namesAFile($target), ARRAY_FILTER_USE_BOTH);

        return [] !== $entries && $valid === $entries ? array_map(strval(...), array_keys($valid)) : throw JobImageNotBuilt::unusableCliManifest($lock, 'it records no executable of '.$package);
    }

    // A relative path that ends in a file inside the package, because npm links no command for a target such as ".", "/", "bin/.." or "bin\\..", and no path holds a NUL byte.
    private static function namesAFile(mixed $target): bool
    {
        if (!is_string($target) || '' === $target || str_starts_with($target, '/') || str_contains($target, '\\') || str_contains($target, "\0")) {
            return false;
        }

        $parts = explode('/', $target);
        $depth = 0;

        foreach ($parts as $part) {
            $depth += match ($part) {
                '', '.' => 0,
                '..' => -1,
                default => 1,
            };

            if ($depth < 0) {
                return false;
            }
        }

        return $depth > 0 && !in_array(end($parts), ['', '.', '..'], true);
    }
}
