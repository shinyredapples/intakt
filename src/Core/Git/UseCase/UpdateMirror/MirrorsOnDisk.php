<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\UpdateMirror;

use Intakt\Core\Git\Contract\MirrorFolders;
use Intakt\Core\Git\Contract\MirrorPaths;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\ProjectNameRefused;
use NoDiscard;
use Symfony\Component\Process\Exception\ExceptionInterface;

final readonly class MirrorsOnDisk implements MirrorFolders
{
    private const string SUFFIX = '.git';

    public function __construct(
        private UpdateMirror $update,
        private Mirrors $mirrors,
    ) {
    }

    #[NoDiscard]
    public function existing(): MirrorPaths
    {
        $directory = $this->mirrors->directory;
        if (!is_dir($directory) || !is_readable($directory)) {
            return new MirrorPaths();
        }

        // Listed by name and never by a pattern, because a pattern would give brackets in the install's path a meaning.
        $entries = scandir($directory);

        return false === $entries ? new MirrorPaths() : new MirrorPaths(...array_filter(array_map($this->mirrorNamed(...), $entries), static fn (?string $path): bool => null !== $path));
    }

    #[NoDiscard]
    public function mirrorOf(string $project): ?string
    {
        try {
            // Through the update's own naming, so a staging folder or any other name no update writes to is left out.
            $path = $this->mirrors->pathOf($project);

            return $this->update->isMirror($path) ? $path : null;
        } catch (ProjectNameRefused|RepositoryAttributesRefused|ExceptionInterface) {
            // Because an update of a folder whose name is refused or whose check cannot be answered fails on that, before it measures any disk.
            return null;
        }
    }

    private function mirrorNamed(string $entry): ?string
    {
        return str_ends_with($entry, self::SUFFIX) ? $this->mirrorOf(substr($entry, 0, -strlen(self::SUFFIX))) : null;
    }
}
