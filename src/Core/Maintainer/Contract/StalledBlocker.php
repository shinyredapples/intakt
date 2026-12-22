<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\ChangeAddress;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The finding is text and no Finding, because the owner action shows what held the blocker when it was raised, also after a later review changed the findings.
#[Exclude]
final readonly class StalledBlocker
{
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
        public string $finding,
        public DateTimeImmutable $greenAt,
        public DateTimeImmutable $since,
    ) {
    }

    // "#4871" for a pull request, else the address itself, so a card never names a blocker without a name.
    public function name(): string
    {
        $number = ChangeAddress::pullRequestNumber($this->change);

        return null === $number ? $this->change : '#'.$number;
    }

    public function isOf(string $project, string $change): bool
    {
        return $this->project === $project && ChangeAddress::sameChange($this->change, $change);
    }

    // Without the moments, because a later check of the same stall reads a later time and must not raise it again.
    public function isTheSameStallAs(self $other): bool
    {
        return $this->isOf($other->project, $other->change) && $this->head === $other->head && $this->finding === $other->finding;
    }
}
