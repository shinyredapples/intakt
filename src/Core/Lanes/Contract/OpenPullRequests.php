<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use DateTimeImmutable;
use Intakt\Core\Lanes\Domain\HeadsInFlightLimit;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The open pull requests a project's fill last counted against its limit on heads in flight; no count until a fill read one, because only a fill that would start a new task reads the forge for it.
#[Exclude]
final readonly class OpenPullRequests
{
    public function __construct(
        public int $limit,
        public ?int $open = null,
        public ?DateTimeImmutable $countedAt = null,
        public bool $startedOnExpiringRoom = false,
    ) {
    }

    public function withANewTaskStartedOnExpiringRoom(): self
    {
        return clone($this, ['startedOnExpiringRoom' => true]);
    }

    public function isLimitOff(): bool
    {
        return new HeadsInFlightLimit($this->limit)->isOff();
    }

    public function holdsNewTasks(): bool
    {
        return null !== $this->open && !new HeadsInFlightLimit($this->limit)->admitsABuildBeside($this->open);
    }
}
