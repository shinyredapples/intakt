<?php

declare(strict_types=1);

namespace Intakt\Plugin\PhpLanguage\Domain;

use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The lookups for one head, bounded together, because the watcher's pass runs them one after another and every other pull request waits meanwhile. None after the first that failed, because the change is then unread anyway.
#[Exclude]
final class TagLookups
{
    private const string TIME = '+30 seconds';

    private const float SECONDS_EACH = 10;

    private readonly DateTimeImmutable $until;

    // Kept for this head only, because a second merge base asks for the same tags, while a tag can move before the next read.
    /** @var array<string, ?string> */
    private array $answers = [];

    private bool $missedOne = false;

    public function __construct(
        private readonly UpstreamTags $tags,
        private readonly ClockInterface $clock,
    ) {
        $this->until = $clock->now()->modify(self::TIME);
    }

    /**
     * @throws UpstreamTagNotRead
     */
    public function commitOf(string $repositoryUrl, string $tag): ?string
    {
        // Joined by a space, because neither a URL nor a tag holds one.
        $asked = $repositoryUrl.' '.$tag;
        if (array_key_exists($asked, $this->answers)) {
            return $this->answers[$asked];
        }

        if ($this->missedOne) {
            throw UpstreamTagNotRead::because('an earlier lookup failed, so this one was not tried');
        }

        $left = $this->secondsLeft();
        if ($left <= 0) {
            $this->missedOne = true;

            throw UpstreamTagNotRead::because('the lookups before it took too long');
        }

        // At most what is left, so the last lookup ends with the limit and not up to one lookup after it.
        try {
            return $this->answers[$asked] = $this->tags->commitOf($repositoryUrl, $tag, min(self::SECONDS_EACH, $left));
        } catch (UpstreamTagNotRead $unread) {
            $this->missedOne = true;

            throw $unread;
        }
    }

    public function areComplete(): bool
    {
        return !$this->missedOne;
    }

    private function secondsLeft(): float
    {
        return (float) $this->until->format('U.u') - (float) $this->clock->now()->format('U.u');
    }
}
