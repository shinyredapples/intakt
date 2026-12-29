<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Plugin\Forge\Contract\CommentBodies;
use Intakt\Plugin\Forge\Contract\CommitId;

// The comments the owner reads, in as many parts as the forge's comment limit needs, because the request lists every protected change of the head: docs/design/05-architecture/08-merge.md
final readonly class OwnerAskText
{
    private const string HEADING = '**Waiting for the owner** (head %s)';
    private const string CONTINUED = '**Waiting for the owner** (head %s), continued';
    private const string PROTECTED = 'This head touches protected paths, so it merges only once the owner has approved this head.';
    private const string BOT = 'A dependency bot opened this pull request, so it merges only once the owner has approved this head.';
    private const string UNREADABLE = 'Intakt could not read which paths this head changes, so it counts as protected.';
    private const string LISTED = 'Protected paths:';
    // Bytes per part of the ask, below GitHub's 65536 characters per comment with room for the marker, because a part past the limit is refused and a byte is never fewer characters.
    private const int PART_BYTES = 60000;
    // Each written as an entity, because GitHub renders markdown inside <code>, and a newline, a comment opener, emphasis or an issue link in a file name would forge a line of the ask or hide the rest of it.
    private const string MARKUP = '/[&<>"\'`\\\\*_#\[\]~|!()]/';

    public function of(CommitId $head, ProtectedChanges $changes, OutcomeCause $cause): CommentBodies
    {
        $lines = [sprintf(self::HEADING, $head->hash), '', OutcomeCause::DependencyBot === $cause ? self::BOT : self::PROTECTED];

        // The reason stays in the ledger, because git's message may name folders of the machine Intakt runs on.
        if (null !== $changes->unreadable) {
            $lines = [...$lines, '', self::UNREADABLE];
        }

        if ($changes->paths->isEmpty()) {
            return new CommentBodies(implode("\n", $lines));
        }

        $parts = [];
        $part = implode("\n", [...$lines, '', self::LISTED]);
        $listed = 0;
        foreach (array_map($this->lineOf(...), [...$changes->paths]) as $line) {
            // A part ends only after a path, so no part is posted that lists none.
            if ($listed > 0 && strlen($part) + 1 + strlen($line) > self::PART_BYTES) {
                $parts[] = $part;
                $part = sprintf(self::CONTINUED, $head->hash)."\n";
                $listed = 0;
            }

            $part .= "\n".$line;
            ++$listed;
        }

        return new CommentBodies(...[...$parts, $part]);
    }

    // Control bytes and backslashes spelled out first, so a newline in a name stays on its line; invalid UTF-8 replaced, because git allows any bytes in a file name and the forge takes only text.
    private function lineOf(string $path): string
    {
        $spelled = mb_scrub(addcslashes($path, "\0..\37\177\\"), 'UTF-8');

        return '- <code>'.preg_replace_callback(self::MARKUP, static fn (array $match): string => '&#'.ord($match[0]).';', $spelled).'</code>';
    }
}
