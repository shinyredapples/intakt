<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Reads the unified diff a forge returns for the whole change, one file at a time; a binary file has no hunk and so no lines.
final class PatchReader
{
    /** @var list<PatchedFile> */
    private array $files = [];
    private ?string $path = null;
    private ?string $oldPath = null;
    private bool $inHunk = false;
    /** @var list<ChangeBlock> */
    private array $blocks = [];
    /** @var list<string> */
    private array $removed = [];
    /** @var list<string> */
    private array $added = [];

    /**
     * @return list<PatchedFile>
     */
    public static function read(string $patch): array
    {
        $reader = new self();
        foreach (explode("\n", $patch) as $line) {
            $reader->take($line);
        }

        return $reader->finish();
    }

    private function take(string $line): void
    {
        if (str_starts_with($line, 'diff --git ')) {
            $this->endFile();
            $this->path = self::pathOf($line);

            return;
        }

        $this->inHunk ? $this->takeInHunk($line) : $this->takeHeader($line);
    }

    private function takeHeader(string $line): void
    {
        match (true) {
            str_starts_with($line, '--- a/') => $this->oldPath = substr($line, 6),
            str_starts_with($line, '+++ b/') => $this->path = substr($line, 6),
            '+++ /dev/null' === $line => $this->path = $this->oldPath ?? $this->path,
            str_starts_with($line, '@@') => $this->inHunk = true,
            default => null,
        };
    }

    private function takeInHunk(string $line): void
    {
        match (true) {
            str_starts_with($line, '@@') => $this->endBlock(),
            str_starts_with($line, '+') => $this->added[] = substr($line, 1),
            str_starts_with($line, '-') => $this->removed[] = substr($line, 1),
            str_starts_with($line, '\\') => null,
            default => $this->endBlock(),
        };
    }

    private function endBlock(): void
    {
        if ([] !== $this->removed || [] !== $this->added) {
            $this->blocks[] = new ChangeBlock($this->removed, $this->added);
        }

        $this->removed = [];
        $this->added = [];
    }

    private function endFile(): void
    {
        $this->endBlock();
        if (null !== $this->path && [] !== $this->blocks) {
            $this->files[] = new PatchedFile($this->path, $this->blocks);
        }

        $this->path = null;
        $this->oldPath = null;
        $this->inHunk = false;
        $this->blocks = [];
    }

    /**
     * @return list<PatchedFile>
     */
    private function finish(): array
    {
        $this->endFile();

        return $this->files;
    }

    private static function pathOf(string $line): string
    {
        $names = substr($line, strlen('diff --git '));
        $at = strrpos($names, ' b/');

        return false === $at ? '' : substr($names, $at + 3);
    }
}
