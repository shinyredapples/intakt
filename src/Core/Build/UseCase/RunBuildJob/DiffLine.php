<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use HashContext;

// Only the first bytes of a line wait until they show whether it is content, so a diff line of any length is hashed as git prints it.
final readonly class DiffLine
{
    // Lines that name blobs or positions rather than content, because whitespace moves positions and changes blob ids.
    private const array NO_CONTENT = ['index ', '@@', '\\'];

    // Left out because a line of only "+" or "-" adds or removes a blank line, and a blank line is whitespace.
    private const array BLANK = ['', '+', '-'];

    private function __construct(
        private DiffLineMode $mode,
        private string $held,
    ) {
    }

    public static function begun(): self
    {
        return new self(DiffLineMode::Starting, '');
    }

    public function fed(HashContext $context, string $output): self
    {
        $line = $this;
        $pieces = preg_split('/(?<=\n)/', $output, -1, PREG_SPLIT_NO_EMPTY);

        foreach (false === $pieces ? [] : $pieces as $piece) {
            $line = $line->next($context, $piece);
        }

        return $line;
    }

    private function next(HashContext $context, string $piece): self
    {
        return match ($this->mode) {
            DiffLineMode::Starting => $this->started($context, $this->held.$piece),
            DiffLineMode::Header => str_ends_with($piece, "\n") ? self::begun() : $this,
            DiffLineMode::Pending => $this->pending($context, $this->held.$this->stripped($piece)),
            DiffLineMode::Hashing => $this->hashed($context, $this->stripped($piece)),
        };
    }

    private function started(HashContext $context, string $start): self
    {
        $ended = str_ends_with($start, "\n");

        if (!$ended && strlen($start) < max(array_map(strlen(...), self::NO_CONTENT))) {
            return new self(DiffLineMode::Starting, $start);
        }

        if (array_any(self::NO_CONTENT, static fn (string $prefix): bool => str_starts_with($start, $prefix))) {
            return $ended ? self::begun() : new self(DiffLineMode::Header, '');
        }

        return $this->pending($context, $this->stripped($start));
    }

    private function pending(HashContext $context, string $kept): self
    {
        $ended = str_ends_with($kept, "\n");
        $content = $ended ? substr($kept, 0, -1) : $kept;

        if (strlen($content) > 1 || ($ended && !in_array($content, self::BLANK, true))) {
            return $this->hashed($context, $kept);
        }

        return $ended ? self::begun() : new self(DiffLineMode::Pending, $kept);
    }

    private function hashed(HashContext $context, string $text): self
    {
        hash_update($context, $text);

        return str_ends_with($text, "\n") ? self::begun() : new self(DiffLineMode::Hashing, '');
    }

    // The line break stays, so the hash still tells the lines apart.
    private function stripped(string $text): string
    {
        return (string) preg_replace('/[^\S\n]+/', '', $text);
    }
}
