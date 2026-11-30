<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\SavedAgentSessions;
use Override;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

// Only the folders each CLI saves sessions in, under the homes config/packages/ai.php and CodexLogins give it, because a login or a configuration file next to them must outlive any retention.
final readonly class SavedAgentSessionFiles implements SavedAgentSessions
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var')]
        private string $var,
    ) {
    }

    #[Override]
    public function deleteLastChangedBefore(DateTimeImmutable $cutoff): void
    {
        $folders = $this->sessionFolders();

        if ([] === $folders) {
            return;
        }

        $expired = Finder::create()->files()->ignoreDotFiles(false)->in($folders)->filter(static fn (SplFileInfo $file): bool => $file->getMTime() < $cutoff->getTimestamp());

        foreach ($expired as $file) {
            $this->removeIfStillInside($file, $folders);
        }
    }

    /**
     * @return list<string>
     */
    private function sessionFolders(): array
    {
        $var = realpath($this->var);

        if (false === $var) {
            return [];
        }

        return array_values(array_filter(
            [...$this->foldersMatching($var.'/claude-code{,-*}/.claude/projects'), ...$this->foldersMatching($var.'/codex/homes/*/sessions')],
            self::hasNoLinkOnTheWay(...),
        ));
    }

    /**
     * @return list<string>
     */
    private function foldersMatching(string $pattern): array
    {
        $found = glob($pattern, GLOB_BRACE | GLOB_ONLYDIR);

        return false === $found ? [] : $found;
    }

    // The CLI that writes these folders runs an agent, so any part of the path may have become a link to a folder outside the store since the listing.
    /**
     * @param list<string> $folders
     */
    private function removeIfStillInside(SplFileInfo $file, array $folders): void
    {
        $parent = $file->getPath();

        if (!self::hasNoLinkOnTheWay($parent)) {
            return;
        }

        foreach ($folders as $folder) {
            if ($parent === $folder || str_starts_with($parent, $folder.'/')) {
                new Filesystem()->remove($file->getPathname());

                return;
            }
        }
    }

    private static function hasNoLinkOnTheWay(string $folder): bool
    {
        return realpath($folder) === $folder;
    }
}
