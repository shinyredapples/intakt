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
        new Filesystem()->remove(array_map(static fn (SplFileInfo $file): string => $file->getPathname(), iterator_to_array($expired, false)));
    }

    /**
     * @return list<string>
     */
    private function sessionFolders(): array
    {
        return [...$this->foldersMatching('/claude-code{,-*}/.claude/projects'), ...$this->foldersMatching('/codex/homes/*/sessions')];
    }

    /**
     * @return list<string>
     */
    private function foldersMatching(string $pattern): array
    {
        $found = glob($this->var.$pattern, GLOB_BRACE | GLOB_ONLYDIR);

        return false === $found ? [] : $found;
    }
}
