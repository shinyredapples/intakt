<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

// The files `git diff --raw -z` names, read as git prints them, because the builder chose how many files its bundle changes.
final readonly class ChangedFiles
{
    // More files than any one build changes; past it the tip reads as no progress, never as the commit ids.
    private const int MOST = 10000;

    // Git prints a path and the line before it in far less, so a longer field is no diff git wrote.
    private const int MOST_FIELD = 65536;

    private const string ENTRY = '/^:(\d{6}) (\d{6}) ([0-9a-f]{40}|[0-9a-f]{64}) ([0-9a-f]{40}|[0-9a-f]{64}) [A-Z]\d*$/D';

    // A submodule's pointer names a commit, not content the bundle carries.
    private const string SUBMODULE = '160000';

    /**
     * @param iterable<string> $output
     *
     * @return list<array{string, string, string}>|null the path, the blob before and the blob after, or null for output that is no raw diff
     */
    public function in(iterable $output): ?array
    {
        $files = [];
        $held = '';
        $entry = null;

        foreach ($output as $chunk) {
            $held .= $chunk;
            $offset = 0;

            while (false !== ($end = strpos($held, "\0", $offset))) {
                $field = substr($held, $offset, $end - $offset);
                $offset = $end + 1;

                if (null === $entry) {
                    $entry = $this->entryOf($field);

                    continue;
                }

                if ([] === $entry || count($files) >= self::MOST) {
                    return null;
                }

                if (!in_array(self::SUBMODULE, [$entry[1], $entry[2]], true)) {
                    $files[] = [$field, $entry[3], $entry[4]];
                }

                $entry = null;
            }

            $held = substr($held, $offset);

            if (strlen($held) > self::MOST_FIELD) {
                return null;
            }
        }

        return '' === $held && null === $entry ? $files : null;
    }

    /**
     * @return list<string> the matched entry, or none for a line that is no entry
     */
    private function entryOf(string $field): array
    {
        return 1 === preg_match(self::ENTRY, $field, $entry) ? $entry : [];
    }
}
