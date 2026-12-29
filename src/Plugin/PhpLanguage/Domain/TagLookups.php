<?php

declare(strict_types=1);

namespace Intakt\Plugin\PhpLanguage\Domain;

use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The lookups of one decision, bounded together, because the watcher's pass runs them one after another and every other pull request waits meanwhile. None after the first that failed, because the decision is then unread and made again later.
#[Exclude]
final class TagLookups implements UpstreamTags
{
    private const string TIME = '+30 seconds';

    private readonly DateTimeImmutable $until;

    private bool $missedOne = false;

    public function __construct(
        private readonly UpstreamTags $tags,
        private readonly ClockInterface $clock,
    ) {
        $this->until = $clock->now()->modify(self::TIME);
    }

    public function commitOf(string $repositoryUrl, string $tag): ?string
    {
        if ($this->missedOne) {
            throw UpstreamTagNotRead::because('an earlier lookup failed, so this one was not tried');
        }

        if ($this->clock->now() >= $this->until) {
            $this->missedOne = true;

            throw UpstreamTagNotRead::because('the lookups before it took too long');
        }

        try {
            return $this->tags->commitOf($repositoryUrl, $tag);
        } catch (UpstreamTagNotRead $unread) {
            $this->missedOne = true;

            throw $unread;
        }
    }

    public function areComplete(): bool
    {
        return !$this->missedOne;
    }
}
