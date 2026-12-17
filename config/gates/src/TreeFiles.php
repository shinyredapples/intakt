<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because one git call per file made the docs gate slow on a long list, a commit's files are read in two calls whatever their number.
final readonly class TreeFiles
{
    public const string FOLDER_MODE = '040000';

    private const array REGULAR_FILE_MODES = ['100644', '100755'];
    // Because git prints "-" for the size of a submodule and "BAD" for a missing object, such an entry fails only when that file is read.
    private const string ENTRY = '/\A([0-7]{6}) [a-z]+ ([0-9a-f]+) +([0-9]+|-|BAD)\t(.+)\z/s';

    /**
     * @param list<string> $pathspecs
     *
     * @return array<string, array{mode: string, object: string, size: ?int}>
     *
     * @throws ScopeFailure
     */
    public function listed(Workspace $workspace, string $commit, array $pathspecs): array
    {
        return $this->listing($workspace, ['-r', $commit, '--', ...$pathspecs]);
    }

    // Because a recursive listing never names a folder, an empty one included, one path is also listed without recursion, a folder there under its own path.
    /**
     * @return ?array{mode: string, object: string, size: ?int}
     *
     * @throws ScopeFailure
     */
    public function entryAt(Workspace $workspace, string $commit, string $path): ?array
    {
        return $this->listing($workspace, [$commit, '--', $path])[$path] ?? null;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<string, array{mode: string, object: string, size: ?int}>
     *
     * @throws ScopeFailure
     */
    private function listing(Workspace $workspace, array $arguments): array
    {
        $listing = $workspace->git(['ls-tree', '-l', '-z', ...$arguments]);

        if (!$listing->succeeded()) {
            throw new ScopeFailure($listing->firstErrorLine());
        }

        $entries = [];

        foreach (array_filter(explode("\0", $listing->output), static fn (string $line): bool => '' !== $line) as $line) {
            if (1 !== preg_match(self::ENTRY, $line, $parts)) {
                throw new ScopeFailure('git ls-tree printed an entry it does not document: '.$line);
            }

            $entries[$parts[4]] = ['mode' => $parts[1], 'object' => $parts[2], 'size' => ctype_digit($parts[3]) ? (int) $parts[3] : null];
        }

        return $entries;
    }

    // Because git prints the shown blobs back to back, the sizes the listing gave cut them apart, and output of another length fails instead of being misread.
    /**
     * @param array<string, array{mode: string, object: string, size: ?int}> $entries
     *
     * @return array<string, string>
     *
     * @throws ScopeFailure
     */
    public function contents(Workspace $workspace, array $entries): array
    {
        // A link or a submodule is never followed, so like in the working tree it reads as an empty file.
        $contents = array_map(static fn (): string => '', $entries);
        $regular = [];

        foreach ($entries as $path => $entry) {
            if (in_array($entry['mode'], self::REGULAR_FILE_MODES, true)) {
                $regular[$path] = ['object' => $entry['object'], 'size' => $entry['size'] ?? throw new ScopeFailure('cannot read '.$path.', its object '.$entry['object'].' is missing')];
            }
        }

        if ([] === $regular) {
            return $contents;
        }

        $shown = $workspace->git(['show', '--no-textconv', ...array_column($regular, 'object'), '--']);
        $expected = array_sum(array_column($regular, 'size'));

        if (!$shown->succeeded()) {
            throw new ScopeFailure($shown->firstErrorLine());
        }

        if (strlen($shown->output) !== $expected) {
            throw new ScopeFailure('git show printed '.strlen($shown->output).' bytes for files of '.$expected.' bytes');
        }

        $offset = 0;

        foreach ($regular as $path => $entry) {
            $contents[$path] = substr($shown->output, $offset, $entry['size']);
            $offset += $entry['size'];
        }

        return $contents;
    }
}
