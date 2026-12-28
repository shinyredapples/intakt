<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// Names the decision and not the head, so a later head that keeps it finds the question whose record failed instead of posting it again.
final readonly class OwnerDecisionMarker
{
    private const string MARKER = '<!-- intakt-owner-decision: %s part %d -->';

    public string $text;

    public function __construct(string $decision, int $part)
    {
        $this->text = sprintf(self::MARKER, $decision, $part);
    }

    public function marks(string $body): bool
    {
        return VerdictComments::endsWithMarker($body, $this->text);
    }
}
