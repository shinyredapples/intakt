<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\CommitId;

// One marker per part of an ask, so a retry posts the part an earlier try did not reach; it names the head and not the round, so a later round of the head finds an ask whose record failed instead of asking again. It names nothing of the text, because a retry can read other protected paths than the earlier try (an unreadable mirror that recovered), and the owner is still asked once.
final readonly class OwnerAskMarker
{
    private const string MARKER = '<!-- intakt-owner-ask: %s part %d%s -->';
    // The verdict that raised the request, which no comparison of two markers counts, because a head gets one request whatever raised it.
    private const string RAISED_BY = ' raised by ';
    private const string MARKER_OF_THE_PART = '/<!-- intakt-owner-ask: %s part %d(?:'.self::RAISED_BY.'([0-9a-f]{64}))? -->$/D';
    // The heading and the markers of earlier releases, which named the round, later with a digest of the text, so only the heading tells which head such an ask is about.
    private const string EARLIER_HEADING = '**Waiting for the owner** (head %s)';
    private const string EARLIER_MARKER = '/<!-- intakt-owner-ask: \S+ (?:[0-9a-f]{64} )?part %d -->$/D';

    public string $text;

    public function __construct(
        private CommitId $head,
        private int $part,
        ?string $raisedBy = null,
    ) {
        $this->text = sprintf(self::MARKER, $head->hash, $part, null === $raisedBy ? '' : self::RAISED_BY.$raisedBy);
    }

    public function marks(string $body): bool
    {
        return [] !== $this->markerIn($body) || $this->marksAsEarlierReleasesDid($body);
    }

    public function raisedByIn(string $body): ?string
    {
        return $this->markerIn($body)[1] ?? null;
    }

    /**
     * @return array<string>
     */
    private function markerIn(string $body): array
    {
        preg_match(sprintf(self::MARKER_OF_THE_PART, $this->head->hash, $this->part), rtrim($body), $found);

        return $found;
    }

    // Counted after an upgrade, because an ask whose ledger line failed under the earlier release is retried by this one, and the owner is asked once per head.
    private function marksAsEarlierReleasesDid(string $body): bool
    {
        return str_starts_with($body, sprintf(self::EARLIER_HEADING, $this->head->hash))
            && 1 === preg_match(sprintf(self::EARLIER_MARKER, $this->part), rtrim($body));
    }
}
