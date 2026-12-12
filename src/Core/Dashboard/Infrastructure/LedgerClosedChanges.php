<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\ChangeState;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// From the watcher's head_forgotten and head_reopened lines, by their place in the read and not their time, because a pull request closed in the same second its round started must not count as closed after it; nested by project and canonical change rather than joined into one key, because a project name or an address may hold any separator. Built per read by LedgerRounds, never a service.
#[Exclude]
final class LedgerClosedChanges
{
    /** @var array<string, array<string, int>> */
    private array $forgotten = [];

    /** @var array<string, array<string, int>> */
    private array $reopened = [];

    public function add(RecordedEvent $recorded, int $place): void
    {
        $this->placeIn($this->forgotten, $recorded, $place);
    }

    public function reopen(RecordedEvent $recorded, int $place): void
    {
        $this->placeIn($this->reopened, $recorded, $place);
    }

    // Closed only by a line after the start, because a pull request reopened with a new head starts a round after the line; and only when no reopening came after the close, because one reopened at the same head starts no new round.
    public function stateAfter(string $project, string $change, int $startedAt): ChangeState
    {
        $canonical = ChangeAddress::canonical($change);
        $closedAt = $this->forgotten[$project][$canonical] ?? 0;

        return $closedAt > $startedAt && $closedAt > ($this->reopened[$project][$canonical] ?? 0) ? ChangeState::Closed : ChangeState::Open;
    }

    /**
     * @param array<string, array<string, int>> $places
     */
    private function placeIn(array &$places, RecordedEvent $recorded, int $place): void
    {
        $fields = PayloadFields::of($recorded);
        $project = $fields->text('project');
        $change = $fields->text('change');

        if (null !== $project && null !== $change) {
            $places[$project][ChangeAddress::canonical($change)] = $place;
        }
    }
}
