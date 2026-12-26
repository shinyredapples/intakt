<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// The owner's `changes <sha>` with the note after it. An edited comment counts here, unlike an approval (PushApproval), because a send-back can only stop a head, and an owner who corrects their note must not lose it; it counts from its last edit (GitHubOwnerApprovals).
final readonly class OwnerSendBack
{
    // The full commit id only, as for an approval, and nothing after it that would make it another id.
    private const string COMMAND = '/\Achanges\s+%s(?![0-9a-z])[:,]?\s*(.*)\z/si';

    public function noteIn(IssueComment $comment, string $owner, string $head): ?string
    {
        if (!$comment->byPerson || 0 !== strcasecmp($comment->author, $owner)) {
            return null;
        }

        return 1 === preg_match(sprintf(self::COMMAND, preg_quote($head, '/')), trim($comment->body), $command) ? $command[1] : null;
    }
}
