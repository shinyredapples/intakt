<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Refuses tracked files that the `.gitignore` files exclude; local excludes (.git/info/exclude, core.excludesFile) do not count, because they differ per clone.
final readonly class IgnoredFilesGate implements Gate
{
    private const string DIFFERING_RULES = 'working-tree .gitignore differs from the index; stage or revert it so the gate judges the rules that will be committed';

    // Holds a space, so no attribute value check-attr prints can equal it.
    private const string AMBIGUOUS = 'switch or string';

    // The printed values a string assignment shares with a switch whose checkout differs: a string `ident=set` expands nothing, a string `text` or `crlf` of "set" or "unset" decides no line ends.
    private const array STRING_LOOKALIKES = ['ident' => ['set'], 'text' => ['set', 'unset'], 'crlf' => ['set', 'unset']];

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
        $present = array_filter(array_keys($staged), static fn (string $path): bool => is_file($workspace->root.'/'.$path) && !is_link($workspace->root.'/'.$path));
        $matching = $this->filesMatchingTheirBlobs($workspace, array_filter(array_intersect_key($staged, array_flip($present)), static fn (?string $blob): bool => null !== $blob), $entries);

        return array_values(array_filter(
            array_keys($staged),
            static fn (string $path): bool => null === $staged[$path] ? in_array($path, $present, true) : !in_array($path, $matching, true),
        ));
    }

    /**
     * @return list<array{mode: string, blob: string, stage: string, path: string}>
     */
    private function stagedEntries(Workspace $workspace): array
    {
        $result = $workspace->git(['ls-files', '-s', '-z']);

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
        $attributes = $this->withAmbiguousSwitches($workspace, $this->stagedAttributes($workspace, $paths), $entries);

        // Because the raw hash says only that the working tree holds the clean blob, which is what CI reads only when checkout converts nothing that changes the rules: no charset and no ident expansion.
        return array_values(array_filter(
            $paths,
            fn (string $path): bool => (null === $this->convertingEncoding($attributes[$path]) && !in_array($attributes[$path]['ident'], ['set', self::AMBIGUOUS], true) && $hashes[$path] === $blobs[$path])
                || $this->sameRulesAfterCheckoutConversion(
                    $this->stagedCheckout($this->stagedText($workspace, $blobs[$path]), $blobs[$path], $attributes[$path]),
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
     * @param array<string, array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string}> $attributes
     * @param list<array{mode: string, blob: string, stage: string, path: string}>                                        $entries
     *
     * @return array<string, array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string}>
     */
    private function withAmbiguousSwitches(Workspace $workspace, array $attributes, array $entries): array
    {
        // Because check-attr prints `ident` and the string `ident=set` both as "set", and `-text` and `text=unset` both as "unset", yet checkout expands only for the switch and converts line ends for the string, a printed value that a staged .gitattributes also assigns as a string is marked ambiguous; a substring match, so a false hit only fails closed.
        $printed = array_filter(self::STRING_LOOKALIKES, static fn (array $values, string $name): bool => array_any($attributes, static fn (array $path): bool => in_array($path[$name], $values, true)), ARRAY_FILTER_USE_BOTH);

        if ([] === $printed) {
            return $attributes;
        }

        $sources = implode("\n", array_map(
            fn (array $entry): string => $this->stagedText($workspace, $entry['blob']),
            array_filter($entries, static fn (array $entry): bool => '160000' !== $entry['mode'] && 1 === preg_match('/(?:\A|\/)\.gitattributes\z/', $entry['path'])),
        ));

        foreach ($attributes as $path => $values) {
            foreach ($printed as $name => $lookalikes) {
                if (in_array($values[$name], $lookalikes, true) && str_contains($sources, $name.'='.$values[$name])) {
                    $attributes[$path][$name] = self::AMBIGUOUS;
                }
            }
        }

        return $attributes;
    }

    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $attributes
     */
    private function convertingEncoding(array $attributes): ?string
    {
        // Because git converts nothing for an empty value or for UTF-8 under any spelling it matches (case ignored, dash optional), and keeps the bytes as they are.
        $value = $attributes['working-tree-encoding'];

        return in_array($value, ['unspecified', 'unset', 'set', ''], true) || 1 === preg_match('/\Autf-?8\z/i', $value) ? null : $value;
    }

    private function stagedText(Workspace $workspace, string $blob): string
    {
        $result = $workspace->git(['cat-file', 'blob', $blob]);

        if (!$result->succeeded()) {
            throw new ScopeFailure('git cat-file failed: '.$result->firstErrorLine());
        }

        return $result->output;
    }

    // Because checkout expands the ident keyword, then converts line ends, then the charset, the staged text goes through all three in that order; null when one cannot be reproduced, or when an ambiguous ident value would change the text.
    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $attributes
     */
    private function stagedCheckout(string $text, string $blob, array $attributes): ?string
    {
        $expanded = match ($attributes['ident']) {
            'set' => $this->identExpanded($text, $blob),
            self::AMBIGUOUS => $this->identExpanded($text, $blob) === $text ? $text : null,
            default => $text,
        };

        return null === $expanded ? null : $this->checkedOut($expanded, $attributes);
    }

    // Because git's ident checkout writes each plain `$Id$` as `$Id: <blob id> $`, but scans other dollar forms (`$Id: ... $`, `$$Id$`) by rules this gate does not reproduce, a staged text holding any other `$` counts as differing (null); a text without `$Id` is left as it is, as git leaves it.
    private function identExpanded(string $text, string $blob): ?string
    {
        if (!str_contains($text, '$Id')) {
            return $text;
        }

        $parts = explode('$Id$', $text);

        return array_any($parts, static fn (string $part): bool => str_contains($part, '$')) ? null : implode('$Id: '.$blob.' $', $parts);
    }

    // Because git checks the UTF-8 blob out with iconv into the named charset, writing UTF-16LE-BOM (its own name, matched without case and with or without the dash) as a byte order mark and UTF-16LE, and leaves an empty blob as zero bytes; an unknown charset or a character the charset cannot hold leaves the file differing (null), so nothing is ever judged by a guess.
    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $attributes
     */
    private function checkedOut(string $blob, array $attributes): ?string
    {
        $encoding = $this->convertingEncoding($attributes);

        if (null === $encoding || '' === $blob) {
            return $blob;
        }

        $text = $this->lineEnded($blob, $attributes);

        if (null === $text) {
            return null;
        }

        [$charset, $mark] = 1 === preg_match('/\Autf-?16le-bom\z/i', $encoding) ? ['UTF-16LE', "\xFF\xFE"] : [$encoding, ''];

        // Warnings silenced, because iconv reports an unknown charset or an unrepresentable character both as a warning and as false.
        set_error_handler(static fn (): bool => true);

        try {
            $encoded = iconv('UTF-8', $charset, $text);
        } finally {
            restore_error_handler();
        }

        return false === $encoded ? null : $mark.$encoded;
    }

    // Because a CR that checkout writes before an LF becomes rule bytes once the charset encodes the line end as other bytes (IBM037's 0D 25), an encoded file's line ends are converted as git converts them: each LF without a CR before it becomes CR LF under `eol=crlf` unless `text`, or the legacy `crlf` that git asks when `text` decides nothing, marks the file binary; `auto` decides by content and an ambiguous value by an attribute line, which this gate does not reproduce (null); without `eol=crlf` the defaults leave LF as it is.
    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $attributes
     */
    private function lineEnded(string $text, array $attributes): ?string
    {
        if ('crlf' !== $attributes['eol']) {
            return $text;
        }

        $action = $this->lineEndAction($attributes['text']);

        return match ('undefined' === $action ? $this->lineEndAction($attributes['crlf']) : $action) {
            'binary' => $text,
            'text', 'undefined' => preg_replace('/(?<!\r)\n/', "\r\n", $text),
            default => null,
        };
    }

    // Because git maps the switch and the string `input` to text, the unset switch to binary and any other string but `auto` to undefined; `auto` and an ambiguous value are unknown here.
    private function lineEndAction(string $value): string
    {
        return match ($value) {
            'set', 'input' => 'text',
            'unset' => 'binary',
            'auto', self::AMBIGUOUS => 'unknown',
            default => 'undefined',
        };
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
