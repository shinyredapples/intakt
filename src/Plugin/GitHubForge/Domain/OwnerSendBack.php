<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// The owner's `changes <sha>` with the note after it. An edited comment never counts, as for an approval (PushApproval), because every account with write access can edit the owner's comment, and it keeps the owner as its author. An edit the listed times hide is refused by GitHubOwnerApprovals, because only a further read shows it.
final readonly class OwnerSendBack
{
    // The full commit id only, as for an approval, and nothing after it that would make it another id.
    private const string COMMAND = '/\Achanges\s+%s(?![0-9a-z])[:,]?\s*(.*)\z/si';

    public function noteIn(IssueComment $comment, string $owner, string $head): ?string
    {
        if (!$comment->byPerson || null !== $comment->editedAt || 0 !== strcasecmp($comment->author, $owner)) {
            return null;
        }

        return 1 === preg_match(sprintf(self::COMMAND, preg_quote($head, '/')), trim($comment->body), $command) ? $command[1] : null;
    }
}
