<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Kept apart from the run, because only a run of the same origin can replace a cancelled or queued one, see docs/design/05-architecture/08-merge.md.
final readonly class CiRunOrigin
{
    public function __construct(
        public string $name,
        public string $event,
        public ?ChangeId $change,
    ) {
    }

    // By prefix, because pull_request_target runs for a pull request as pull_request does.
    public static function isPullRequestEvent(string $event): bool
    {
        return str_starts_with($event, 'pull_request');
    }

    // Told apart from a push run, because the forge leaves out the pull request of a run from a fork: such a run belongs to a pull request nobody can name, not to every pull request on its commit.
    public function isOfAnUnnamedPullRequest(): bool
    {
        return !$this->change instanceof ChangeId && self::isPullRequestEvent($this->event);
    }

    public function isSameAs(self $other): bool
    {
        return $this->name === $other->name
            && $this->event === $other->event
            && $this->change?->value === $other->change?->value;
    }
}
