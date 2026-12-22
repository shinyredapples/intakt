<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The columns the text of the open list items starts at, because a line indented less ends the item and every block in it (https://spec.commonmark.org/0.31.2/#list-items).
#[Exclude]
final readonly class ItemColumns
{
    private const int TAB_STOP = 4;

    /**
     * @param list<int> $columns
     */
    public function __construct(
        private array $columns = [],
    ) {
    }

    public function holding(string $line): self
    {
        $indent = strspn($this->withSpacesForTabs($line), ' ');

        return '' === trim($line) ? $this : new self(array_values(array_filter($this->columns, static fn (int $column): bool => $column <= $indent)));
    }

    public function with(int $width): self
    {
        return new self([...$this->columns, $this->innermost() + $width]);
    }

    public function innermost(): int
    {
        return array_last($this->columns) ?? 0;
    }

    public function areThoseOf(self $other): bool
    {
        return $this->columns === $other->columns;
    }

    public function textOf(string $line): string
    {
        $spaced = $this->withSpacesForTabs($line);

        return substr($spaced, min($this->innermost(), strspn($spaced, ' ')));
    }

    private function withSpacesForTabs(string $line): string
    {
        $columns = '';

        foreach (str_split(substr($line, 0, strspn($line, " \t"))) as $blank) {
            $columns .= "\t" === $blank ? str_repeat(' ', self::TAB_STOP - strlen($columns) % self::TAB_STOP) : $blank;
        }

        return $columns.ltrim($line, " \t");
    }
}
