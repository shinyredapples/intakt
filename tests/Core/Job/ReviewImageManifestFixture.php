<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Symfony\Component\Filesystem\Filesystem;

// A CLI manifest and its lock as npm writes them, because the shipped pair lists both CLIs and so cannot show a review image without one.
final readonly class ReviewImageManifestFixture
{
    /**
     * @param array<string, string> $executables
     */
    // The commands by package name; returns the manifest's path, which the check reads the lock beside.
    public static function writeInto(string $folder, array $executables): string
    {
        $packages = array_combine(
            array_map(static fn (string $package): string => 'node_modules/'.$package, array_keys($executables)),
            array_map(static fn (string $executable): array => ['version' => '1.0.0', 'bin' => [$executable => 'bin/'.$executable]], $executables),
        );

        new Filesystem()->dumpFile($folder.'/package.json', json_encode(['dependencies' => array_fill_keys(array_keys($executables), '1.0.0')], JSON_THROW_ON_ERROR));
        new Filesystem()->dumpFile($folder.'/package-lock.json', json_encode(['lockfileVersion' => 3, 'packages' => $packages], JSON_THROW_ON_ERROR));

        return $folder.'/package.json';
    }
}
