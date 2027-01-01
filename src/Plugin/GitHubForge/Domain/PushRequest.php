<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use NoDiscard;

// The whole change, never a file list, because an approved one-line workflow edit can run a script nobody was shown.
final readonly class PushRequest
{
    // GitHub refuses a longer comment body, and a change cut to fit would be approved unseen.
    public const int MAX_CHARACTERS = 65536;
    private const string OPENING = '**This change stays local until the owner approves its push.**';
    private const string MARKER = '<!-- intakt-push-request: %s -->';
    // Right before the marker, because a later run rebuilds the list from this commit, whatever the owner said since.
    private const string LISTED_FROM = '<!-- intakt-push-unchanged-since: %s -->';
    private const string COMMIT = '([0-9a-f]{40}|[0-9a-f]{64})';
    private const int SHORTEST_FENCE = 3;

    public function marker(string $commit): string
    {
        return sprintf(self::MARKER, $commit);
    }

    // The list is left out where it alone would make the comment too long, because it only informs and the change is shown without it.
    /**
     * @throws ChangeNotShown
     */
    #[NoDiscard]
    public function for(HeldChange $change, CiScanResult $scan, ?UnchangedFloors $unchanged = null): string
    {
        $this->refuseUnshowable($change->diff);
        $listed = $unchanged instanceof UnchangedFloors && '' !== $unchanged->lines() ? $this->body($change, $scan, $unchanged) : null;
        if (null !== $listed && mb_strlen($listed) <= self::MAX_CHARACTERS) {
            return $listed;
        }

        $body = $this->body($change, $scan, null);

        return mb_strlen($body) <= self::MAX_CHARACTERS
            ? $body
            : throw ChangeNotShown::because(sprintf('the request with its diff is %d characters, more than one comment holds (%d), so the change must be split', mb_strlen($body), self::MAX_CHARACTERS));
    }

    // The commit a text asks about, if it is laid out as a request; whether it is one the owner may answer is the caller's to check.
    public function commitAskedIn(string $body): ?string
    {
        if (!str_starts_with($body, self::OPENING)) {
            return null;
        }

        return $this->commitOf(self::MARKER, '\z', $body);
    }

    public function answeredNamedIn(string $body): ?string
    {
        return $this->commitOf(self::LISTED_FROM, sprintf('\n%s\z', sprintf(preg_quote(self::MARKER, '/'), self::COMMIT)), $body);
    }

    /**
     * @throws ChangeNotShown
     */
    private function refuseUnshowable(string $diff): void
    {
        if (!mb_check_encoding($diff, 'UTF-8')) {
            throw ChangeNotShown::because('the diff is not UTF-8 text, so a comment cannot show it');
        }

        if (str_contains($diff, "\0")) {
            throw ChangeNotShown::because('the diff holds a NUL byte, so a comment cannot show it');
        }
    }

    private function body(HeldChange $change, CiScanResult $scan, ?UnchangedFloors $unchanged): string
    {
        return implode("\n", [
            self::OPENING.' It changes the CI definition, and the workflow scan finds it outside a forge-hosted runner with a read-only token and no secrets, so pushing it would run it on the project\'s runners unreviewed.',
            '',
            'To let exactly this head push, the owner\'s account comments only:',
            '',
            '    approve '.$change->commit,
            '',
            'Approving the push does not approve the merge: the owner is asked again before the change merges.',
            '',
            'What the scan found:',
            '',
            $this->fenced('text', $this->scanLines($scan)),
            '',
            ...$this->unchangedSection($unchanged),
            'The complete change:',
            '',
            $this->fenced('diff', $change->diff),
            '',
            ...($unchanged instanceof UnchangedFloors ? [sprintf(self::LISTED_FROM, $unchanged->answered)] : []),
            $this->marker($change->commit),
        ]);
    }

    private function scanLines(CiScanResult $scan): string
    {
        $lines = array_map(static fn (CiFinding $found): string => sprintf('%s %s line %d: %s: %s', $found->side->value, $found->path, $found->finding->line, $found->finding->risk->value, $found->finding->detail), $scan->findings);

        return implode("\n", [...$lines, ...array_map(static fn (string $path): string => 'ci '.$path, $scan->ciPaths)]);
    }

    // One backtick longer than any run inside, so no line of the text can close the fence and write outside it.
    private function fenced(string $language, string $text): string
    {
        preg_match_all('/`+/', $text, $runs);
        $fence = str_repeat('`', max([self::SHORTEST_FENCE, ...array_map(static fn (string $run): int => strlen($run) + 1, $runs[0])]));

        return $fence.$language."\n".rtrim($text, "\n")."\n".$fence;
    }

    /**
     * @return list<string>
     */
    private function unchangedSection(?UnchangedFloors $unchanged): array
    {
        return $unchanged instanceof UnchangedFloors ? [
            sprintf('Floor files that are the same, bytes and mode, as in `%s`, the commit of your last answer before this request (the diff below still shows the whole change):', $unchanged->answered),
            '',
            $this->fenced('text', $unchanged->lines()),
            '',
        ] : [];
    }

    // The commit named by a hidden line that the given pattern follows.
    private function commitOf(string $line, string $followedBy, string $body): ?string
    {
        $pattern = sprintf('/\n%s%s/', sprintf(preg_quote($line, '/'), self::COMMIT), $followedBy);

        return 1 === preg_match($pattern, $body, $found) ? $found[1] : null;
    }
}
