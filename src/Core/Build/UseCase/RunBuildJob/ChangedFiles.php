<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Generator;

// Read as git prints, because the builder chose how many files its bundle changes and how long their paths are.
final readonly class ChangedFiles
{
    // Past it the tip reads as no progress, never as the commit ids, because an untrusted figure may only make the build look idle sooner.
    private const int MOST = 10000;

    // Git prints a path and the line before it in far less, so a longer field is no diff git wrote.
    private const int MOST_FIELD = 65536;

    // What all tips' files may hold together, 4 MiB, because deeply nested paths let a small bundle name files of many KiB each.
    public const int ROOM = 4194304;

    // What a file costs beyond its path: two object ids and what PHP keeps around them.
    private const int ENTRY_BYTES = 256;

    private const string ENTRY = '/^:(\d{6}) (\d{6}) ([0-9a-f]{40}|[0-9a-f]{64}) ([0-9a-f]{40}|[0-9a-f]{64}) [A-Z]\d*$/D';

    // Because a submodule's pointer names a commit, not content the bundle carries.
    private const string SUBMODULE = '160000';

    /**
     * @param iterable<string> $output
     *
     * @return list<array{string, string, string}>|null
     */
    public function in(iterable $output, int $room = self::ROOM): ?array
    {
        $files = [];
        $entries = $this->entriesOf($this->fieldsOf($output));

        foreach ($entries as [$line, $path]) {
            $entry = $this->entryOf($line);
            $room -= self::ENTRY_BYTES + strlen($path);

            if ([] === $entry || count($files) >= self::MOST || $room < 0) {
                return null;
            }

            $files[] = [$path, ...$entry];
        }

        return true === $entries->getReturn() ? $this->withoutSubmodules($files) : null;
    }

    /**
     * @param list<array{string, string, string}> $files
     */
    public function roomLeft(array $files, int $room = self::ROOM): int
    {
        foreach ($files as [$path]) {
            $room -= self::ENTRY_BYTES + strlen($path);
        }

        return $room;
    }

    /**
     * @param iterable<string> $output
     *
     * @return Generator<int, string, mixed, bool>
     */
    private function fieldsOf(iterable $output): Generator
    {
        $held = '';

        foreach ($output as $chunk) {
            $fields = explode("\0", $held.$chunk);
            $held = array_pop($fields);

            foreach ([...$fields, $held] as $field) {
                if (strlen($field) > self::MOST_FIELD) {
                    return false;
                }
            }

            yield from $fields;
        }

        return '' === $held;
    }

    /**
     * @param Generator<int, string, mixed, bool> $fields
     *
     * @return Generator<int, array{string, string}, mixed, bool>
     */
    private function entriesOf(Generator $fields): Generator
    {
        $line = null;

        foreach ($fields as $field) {
            if (null === $line) {
                $line = $field;

                continue;
            }

            yield [$line, $field];
            $line = null;
        }

        return null === $line && $fields->getReturn();
    }

    /**
     * @return list<string>
     */
    private function entryOf(string $line): array
    {
        return 1 === preg_match(self::ENTRY, $line, $entry) ? array_slice($entry, 1) : [];
    }

    // A pointer's side reads as no file, so a tracked file turned into a pointer still shows its content removed.
    /**
     * @param list<array<int, string>> $files
     *
     * @return list<array{string, string, string}>
     */
    private function withoutSubmodules(array $files): array
    {
        $kept = [];
        foreach ($files as [$path, $modeBefore, $modeAfter, $before, $after]) {
            if (self::SUBMODULE !== $modeBefore || self::SUBMODULE !== $modeAfter) {
                $kept[] = [$path, $this->blobOf($modeBefore, $before), $this->blobOf($modeAfter, $after)];
            }
        }

        return $kept;
    }

    private function blobOf(string $mode, string $id): string
    {
        return self::SUBMODULE === $mode ? str_repeat('0', strlen($id)) : $id;
    }
}
