<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\CommitId;

// Names the decision and not the head, so a later head that keeps it finds the question whose record failed instead of posting it again.
final readonly class OwnerDecisionMarker
{
    private const string MARKER = '<!-- intakt-owner-decision: %s part %d -->';
    // The heading of every question, because the marker names no head.
    private const string HEADING = '/^\*\*Waiting for the owner\*\* \(head ([0-9a-f]{40}|[0-9a-f]{64})\)/';

    public string $text;

    public function __construct(string $decision, int $part)
    {
        $this->text = sprintf(self::MARKER, $decision, $part);
    }

    // Null when the heading is gone, because someone with write access can edit the comment.
    public static function headNamedIn(string $body): ?CommitId
    {
        return 1 === preg_match(self::HEADING, $body, $named) ? new CommitId($named[1]) : null;
    }

    public function marks(string $body): bool
    {
        return VerdictComments::endsWithMarker($body, $this->text);
    }
}
