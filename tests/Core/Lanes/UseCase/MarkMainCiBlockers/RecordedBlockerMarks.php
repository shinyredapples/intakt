<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\MarkMainCiBlockers;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\Blocker;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\FixClaim;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Override;

// Every task claims the audit gate, and the named task fails its read or its mark, so a test sees which tasks the scan still marks after it.
final class RecordedBlockerMarks implements BlockerMarks
{
    /** @var list<int> */
    public array $marked = [];

    public function __construct(
        private readonly ?int $refusedTask = null,
        private readonly ?int $unreadTask = null,
        private readonly ?int $rateLimitedTask = null,
        private readonly bool $owedRefused = false,
    ) {
    }

    #[Override]
    public function claimsOf(string $project, int $task): array
    {
        return match ($task) {
            $this->unreadTask => throw new ForgeReadFailed('GitHub answered 502 to a read.'),
            $this->rateLimitedTask => throw new ForgeRateLimited(new DateTimeImmutable('2026-12-11T10:00:00Z')),
            default => [new FixClaim($task, 'audit')],
        };
    }

    #[Override]
    public function mark(string $project, Blocker $blocker): void
    {
        if ($this->refusedTask === $blocker->claim->task) {
            throw new ForgeWriteFailed('GitHub answered 422 to a write.');
        }

        $this->marked[] = $blocker->claim->task;
    }

    #[Override]
    public function finishOwed(string $project): void
    {
        if ($this->owedRefused) {
            throw new ForgeWriteFailed('Owed issue marks were not made.');
        }
    }
}
