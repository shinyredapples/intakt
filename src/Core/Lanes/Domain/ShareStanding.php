<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Where each project stands against its weekly share: the builds it started this week per percent of share. The shares are weights against each other, so they need not add up to 100.
final readonly class ShareStanding
{
    /**
     * @param array<string, int> $shares the weekly share of each project, in percent
     * @param array<string, int> $starts the builds each project started this week
     */
    public function __construct(
        private array $shares,
        private array $starts,
    ) {
    }

    // Furthest behind its share first, ties by name; a project at share 0 builds nothing, so it is left out.
    /**
     * @return list<string>
     */
    public function order(): array
    {
        $projects = array_map(strval(...), array_keys(array_filter($this->shares, static fn (int $share): bool => $share > 0)));
        usort($projects, $this->furtherBehindFirst(...));

        return $projects;
    }

    // The projects ranked before this one had nothing to build, so only it and those after it still compete for the slot.
    public function from(string $project): self
    {
        $order = $this->order();
        $rivals = array_slice($order, (int) array_search($project, $order, true));

        return new self(array_intersect_key($this->shares, array_flip($rivals)), $this->starts);
    }

    /**
     * @param array<string, int> $starts
     */
    public function withStarts(array $starts): self
    {
        return new self($this->shares, $starts);
    }

    public function putsFirst(string $project): bool
    {
        return array_first($this->order()) === $project;
    }

    // Cross-multiplied, so the comparison of starts per share stays exact in whole numbers; names compared as bytes, because <=> would compare two numeric names as numbers.
    private function furtherBehindFirst(string $one, string $other): int
    {
        return ($this->startsOf($one) * $this->shares[$other] <=> $this->startsOf($other) * $this->shares[$one]) ?: strcmp($one, $other);
    }

    private function startsOf(string $project): int
    {
        return $this->starts[$project] ?? 0;
    }
}
