<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\SavedAgentSessions;
use Override;
use RuntimeException;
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

        $expired = Finder::create()->files()->ignoreDotFiles(false)->ignoreUnreadableDirs()->in($folders)->filter(static fn (SplFileInfo $file): bool => self::lastChangedBefore($file, $cutoff));

        foreach ($expired as $file) {
            $this->removeIfStillInside($file, $folders);
        }
    }

    // A folder that can be listed but not entered still yields the names of its files, whose status then cannot be read: such a file is kept so the other stores still expire.
    private static function lastChangedBefore(SplFileInfo $file, DateTimeImmutable $cutoff): bool
    {
        try {
            return $file->getMTime() < $cutoff->getTimestamp();
        } catch (RuntimeException) {
            return false;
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

        $claudeHomes = $this->entriesOf($var, static fn (string $name): bool => 'claude-code' === $name || str_starts_with($name, 'claude-code-'));
        $codexHomes = $this->entriesOf($var.'/codex/homes', static fn (string $name): bool => !str_starts_with($name, '.'));

        return array_values(array_filter(
            [...array_map(static fn (string $home): string => $home.'/.claude/projects', $claudeHomes), ...array_map(static fn (string $home): string => $home.'/sessions', $codexHomes)],
            fn (string $folder): bool => $this->canBeListed($folder) && $this->hasNoLinkOnTheWay($folder),
        ));
    }

    // Listed by name rather than with glob(), because the configured path may itself hold pattern characters that would match a sibling folder.
    /**
     * @param callable(string): bool $nameMatches
     *
     * @return list<string>
     */
    private function entriesOf(string $folder, callable $nameMatches): array
    {
        if (!$this->canBeListed($folder)) {
            return [];
        }

        $names = scandir($folder);

        if (false === $names) {
            return [];
        }

        $matching = array_filter($names, static fn (string $name): bool => '.' !== $name && '..' !== $name && $nameMatches($name));

        return array_values(array_map(static fn (string $name): string => $folder.'/'.$name, $matching));
    }

    // Checked before listing, because the warning of a folder that cannot be read or entered becomes an exception under the application's error handler and would stop the expiry of the other stores.
    private function canBeListed(string $folder): bool
    {
        return is_dir($folder) && is_readable($folder) && is_executable($folder);
    }

    // The real path is checked right before each delete as a guard against a link left in the store, since the CLI that writes these folders runs an agent.
    /**
     * @param list<string> $folders
     */
    private function removeIfStillInside(SplFileInfo $file, array $folders): void
    {
        $parent = $file->getPath();

        if (!$this->hasNoLinkOnTheWay($parent)) {
            return;
        }

        foreach ($folders as $folder) {
            if ($parent === $folder || str_starts_with($parent, $folder.'/')) {
                new Filesystem()->remove($file->getPathname());

                return;
            }
        }
    }

    private function hasNoLinkOnTheWay(string $folder): bool
    {
        return realpath($folder) === $folder;
    }
}
