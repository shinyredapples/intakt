<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// One rule for the publisher and the later look for what it posted, so the comment that counts as the verdict cannot drift apart between them.
final class VerdictComments
{
    // The marker only at the end, where the post puts it, so a comment that quotes a marker earlier in its text never counts.
    public static function endsWithMarker(string $body, string $marker): bool
    {
        return str_ends_with(rtrim($body), $marker);
    }

    // The whole posted text, as the post writes it, so a comment under the same marker that states another text does not count.
    public static function states(string $body, string $comment, string $marker): bool
    {
        return rtrim($body) === self::markedBody($comment, $marker);
    }

    // The one wire format of a verdict comment, because the post and the comparison with posted comments must build the same text.
    public static function markedBody(string $comment, string $marker): string
    {
        return $comment."\n\n".$marker;
    }
}
