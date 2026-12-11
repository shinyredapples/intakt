<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// Per scope, because a project's page must hold its own newest cards however many newer cards other projects have (#4861); the empty scope is every project, like the project filter's All projects.
final readonly class BoardPage
{
    public int $total;

    /** @var list<Review> */
    public array $cards;

    public int $offset;

    /**
     * @param list<Review> $cards
     */
    // An offset past the last card opens the last page, so an old link never shows an empty column that has cards.
    public function __construct(public string $scope, int $offset, array $cards)
    {
        $this->total = count($cards);
        $this->offset = $offset < $this->total ? $offset : max(0, intdiv($this->total - 1, Board::PAGE_LIMIT) * Board::PAGE_LIMIT);
        $this->cards = array_slice($cards, $this->offset, Board::PAGE_LIMIT);
    }

    public function isFirst(): bool
    {
        return 0 === $this->offset;
    }

    public function nextOffset(): ?int
    {
        $next = $this->offset + Board::PAGE_LIMIT;

        return $next < $this->total ? $next : null;
    }

    public function nextCount(): int
    {
        $next = $this->nextOffset();

        return null === $next ? 0 : min(Board::PAGE_LIMIT, $this->total - $next);
    }
}
