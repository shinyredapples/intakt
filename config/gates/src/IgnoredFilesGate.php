<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Closure;
use Generator;

// Refuses tracked files that the `.gitignore` files exclude; local excludes (.git/info/exclude, core.excludesFile) do not count, because they differ per clone.
final readonly class IgnoredFilesGate implements Gate
{
    private const string DIFFERING_RULES = 'working-tree .gitignore differs from the index; stage or revert it so the gate judges the rules that will be committed';

    public function name(): string
    {
        return 'ignored';
    }

    public function run(Workspace $workspace): GateResult
    {
        if (!$workspace->hasGit()) {
            return GateResult::passedBecause($this->name(), 'no git index in this tree');
        }

        try {
            $ignored = $this->trackedIgnoredPaths($workspace);
            $differing = $this->ruleFilesDifferingFromTheIndex($workspace);
        } catch (ScopeFailure $failure) {
            return GateResult::failedBecause($this->name(), $failure->getMessage());
        }

        $findings = [
            ...array_map(fn (string $path): string => $this->shown($path).': tracked, but .gitignore excludes it', $ignored),
            ...array_map(fn (string $path): string => $this->shown($path).': '.self::DIFFERING_RULES, $differing),
        ];

        if ([] === $findings) {
            return GateResult::passed($this->name());
        }

        return GateResult::withFindings($this->name(), $findings);
    }

    /**
     * @return list<string>
     */
    private function trackedIgnoredPaths(Workspace $workspace): array
    {
        $arguments = ['ls-files', '-z', '--cached', '--ignored', '--exclude-per-directory=.gitignore'];
        $result = $workspace->git($arguments);

        if (!$result->succeeded()) {
            throw new ScopeFailure('git ls-files failed: '.$result->firstErrorLine());
        }

        // Because git lists a conflicted path once per index stage.
        return explode("\0", $result->output)
            |> (static fn (array $paths): array => array_filter($paths, static fn (string $path): bool => '' !== $path))
            |> array_unique(...)
            |> array_values(...);
    }

    /**
     * @return list<string>
     */
    private function ruleFilesDifferingFromTheIndex(Workspace $workspace): array
    {
        // Because ls-files reads the working-tree rules, an unstaged edit could hide a tracked file that CI, judging the committed rules, rejects; blob ids, not stat data, so an edit that keeps size and mtime still counts.
        $entries = $this->stagedEntries($workspace);
        $staged = $this->stagedRuleFiles($entries);
        // Keyed by path, because a list would be searched once per rule file.
        $present = array_filter($staged, static fn (?string $blob, string $path): bool => is_file($workspace->root.'/'.$path) && !is_link($workspace->root.'/'.$path), ARRAY_FILTER_USE_BOTH);
        $matching = array_flip($this->filesMatchingTheirBlobs($workspace, array_filter($present, static fn (?string $blob): bool => null !== $blob), $entries));

        return array_values(array_filter(
            array_keys($staged),
            static fn (string $path): bool => null === $staged[$path] ? array_key_exists($path, $present) : !array_key_exists($path, $matching),
        ));
    }

    /**
     * @return list<array{mode: string, blob: string, stage: string, path: string}>
     */
    private function stagedEntries(Workspace $workspace): array
    {
        // Because a large repository's index must not be held in memory, git lists only the two kinds of file the gate reads.
        $result = $workspace->gitWithPathspecMagic(['ls-files', '-s', '-z', '--', ':(glob)**/.gitignore', ':(glob)**/.gitattributes']);

        if (!$result->succeeded()) {
            throw new ScopeFailure('git ls-files failed: '.$result->firstErrorLine());
        }

        $entries = [];
        foreach (explode("\0", $result->output) as $entry) {
            if (1 === preg_match('/\A(?<mode>\d+) (?<blob>[0-9a-f]+) (?<stage>\d)\t(?<path>.+)\z/s', $entry, $match)) {
                $entries[] = ['mode' => $match['mode'], 'blob' => $match['blob'], 'stage' => $match['stage'], 'path' => $match['path']];
            }
        }

        return $entries;
    }

    /**
     * @param list<array{mode: string, blob: string, stage: string, path: string}> $entries
     *
     * @return array<string, ?string>
     */
    private function stagedRuleFiles(array $entries): array
    {
        // Because git reads no .gitignore that is a symbolic link or a submodule (gitlink) in CI, such an entry stages no rules (null), yet a regular file put in its place locally is read as rules; only stage 0, so a conflicted file is not compared three times.
        $staged = [];
        foreach ($entries as $entry) {
            if ('0' === $entry['stage'] && 1 === preg_match('/(?:\A|\/)\.gitignore\z/', $entry['path'])) {
                $staged[$entry['path']] = in_array($entry['mode'], ['120000', '160000'], true) ? null : $entry['blob'];
            }
        }

        return $staged;
    }

    /**
     * @param array<string, string>                                                $blobs
     * @param list<array{mode: string, blob: string, stage: string, path: string}> $entries
     *
     * @return list<string>
     */
    private function filesMatchingTheirBlobs(Workspace $workspace, array $blobs, array $entries): array
    {
        // Because a file with a working-tree-encoding is checked out in that charset, its bytes matching the UTF-8 blob are not the rules CI reads.
        $paths = array_keys($blobs);

        if ([] === $paths) {
            return [];
        }

        $hashes = $this->workingTreeBlobs($workspace, $paths);
        $checkout = new GitignoreCheckout();
        $attributes = $this->stagedAttributes($workspace, $paths);
        $attributes = $checkout->hasStringLookalikes($attributes) ? $checkout->withAmbiguousValues($attributes, $this->attributeSources($workspace, $entries)) : $attributes;

        return array_values(array_filter(
            $paths,
            fn (string $path): bool => ($checkout->writesTheRawBlob($attributes[$path]) && $hashes[$path] === $blobs[$path])
                || $this->sameRulesAfterCheckoutConversion(
                    $checkout->bytesOf($this->stagedText($workspace, $blobs[$path]), $blobs[$path], $attributes[$path]),
                    $this->workingTreeBytes($workspace, $path),
                ),
        ));
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, string>
     */
    private function workingTreeBlobs(Workspace $workspace, array $paths): array
    {
        $result = $workspace->git(['hash-object', '--', ...$paths]);

        if (!$result->succeeded()) {
            throw new ScopeFailure('git hash-object failed: '.$result->firstErrorLine());
        }

        return array_combine($paths, explode("\n", rtrim($result->output, "\n")));
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string}>
     */
    private function stagedAttributes(Workspace $workspace, array $paths): array
    {
        // Because check-attr only reports and runs no filter, and --cached reads the staged attributes (those CI checks out with) past the hardened empty attribute source; \G, so each record starts where the last ended, since a path holds no NUL, and git reports the five attributes of a path in the order asked.
        $result = $workspace->git(['check-attr', '--cached', '-z', 'working-tree-encoding', 'ident', 'text', 'eol', 'crlf', '--', ...$paths]);

        if (!$result->succeeded()) {
            throw new ScopeFailure('git check-attr failed: '.$result->firstErrorLine());
        }

        preg_match_all('/\G([^\0]*)\0working-tree-encoding\0([^\0]*)\0\1\0ident\0([^\0]*)\0\1\0text\0([^\0]*)\0\1\0eol\0([^\0]*)\0\1\0crlf\0([^\0]*)\0/', $result->output, $records, PREG_SET_ORDER);

        return array_combine(
            array_column($records, 1),
            array_map(static fn (array $record): array => ['working-tree-encoding' => $record[2], 'ident' => $record[3], 'text' => $record[4], 'eol' => $record[5], 'crlf' => $record[6]], $records),
        );
    }

    /**
     * @param list<array{mode: string, blob: string, stage: string, path: string}> $entries
     *
     * @return Generator<int, Closure(): string>
     */
    private function attributeSources(Workspace $workspace, array $entries): Generator
    {
        // Because check-attr --cached reads the .gitattributes of the index, every stage of each one is read as text; a gitlink has no blob to read, and each file is a text of its own, so one file's end and the next one's start form no assignment. Yielded and read only when asked for, so nothing per entry is held past the point where the scan stops. Git skips a UTF-8 byte order mark at the start of an attributes file, so it is dropped there and a comment after it stays a comment.
        foreach ($entries as $entry) {
            if ('160000' !== $entry['mode'] && 1 === preg_match('/(?:\A|\/)\.gitattributes\z/', $entry['path'])) {
                yield fn (): string => (string) preg_replace('/\A\xEF\xBB\xBF/', '', $this->stagedText($workspace, $entry['blob']));
            }
        }
    }

    private function stagedText(Workspace $workspace, string $blob): string
    {
        $result = $workspace->git(['cat-file', 'blob', $blob]);

        if (!$result->succeeded()) {
            throw new ScopeFailure('git cat-file failed: '.$result->firstErrorLine());
        }

        return $result->output;
    }

    // Because a file git could not read holds no rules CI would read.
    private function workingTreeBytes(Workspace $workspace, string $path): ?string
    {
        $bytes = file_get_contents($workspace->root.'/'.$path);

        return false === $bytes ? null : $bytes;
    }

    // Because the hardened call hashes without the repository's attributes (a clean filter it names would run), a checkout that working-tree-encoding, eol=crlf, core.autocrlf or ident converted hashes differently from its clean blob; both sides are compared as the raw bytes git parses, the staged side expanded and encoded as checkout writes it.
    private function sameRulesAfterCheckoutConversion(?string $checkedOut, ?string $workingTree): bool
    {
        return null !== $checkedOut && null !== $workingTree && $this->cleaned($checkedOut) === $this->cleaned($workingTree);
    }

    // Because git's parser drops a CR byte only right before an LF byte, so a carriage return in a charset whose line end is other bytes, such as IBM037's 0D 25, stays part of the rule.
    private function cleaned(string $rules): string
    {
        return str_replace("\r\n", "\n", $rules);
    }

    // Because the full report must name a file the reader can untrack, a path JSON would mangle (not UTF-8), a line break or control would split or hide (C0, DEL, C1 such as U+0085, U+2028, U+2029) or a format character would reorder (U+202E) is quoted as git quotes it; \z, not $, so a trailing newline counts.
    private function shown(string $path): string
    {
        $plain = 1 === preg_match('/\A[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]*\z/u', $path) && !str_starts_with($path, '"');

        return $plain ? $path : '"'.addcslashes($path, "\0..\37\"\\\177..\377").'"';
    }
}
