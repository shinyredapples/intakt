<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// Wider than PushApproval reads an approval, because a note may follow `changes <sha>` and a marker Intakt hides in its own comments must not disguise either command.
final readonly class OwnerDecision
{
    // The full commit id only, because an abbreviated one approves nothing.
    private const string COMMAND = '/\A(?:[\s\0]|<!--.*?-->)*+(?:approve|changes)(?:\s|<!--.*?-->)++(?:[0-9a-f]{64}|[0-9a-f]{40})(?![0-9a-z])/si';

    // A search PCRE cannot finish counts too, because a text nobody could check must not be posted as Intakt's.
    public static function isWrittenIn(string $text): bool
    {
        return 0 !== preg_match(self::COMMAND, $text);
    }
}
