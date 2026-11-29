<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use HashContext;

// Only the first bytes of a line wait until they show whether it is content, so a diff line of any length is hashed as git prints it.
final readonly class DiffLine
{
    // Lines that name blobs or positions rather than content, because whitespace moves positions and changes blob ids.
    private const array NO_CONTENT = ['index ', '@@', '\\'];

    // A line of only "+" or "-" adds or removes a blank line, which is whitespace.
    private const array BLANK = ['', '+', '-'];

    private function __construct(
        private ?string $start,
        private bool $header,
        private string $kept,
        private bool $hashing,
    ) {
    }

    public static function begun(): self
    {
        return new self('', false, '', false);
    }

    public function fed(HashContext $context, string $output): self
    {
        $line = $this;
        $pieces = preg_split('/(?<=\n)/', $output, -1, PREG_SPLIT_NO_EMPTY);

        foreach (false === $pieces ? [] : $pieces as $piece) {
            $line = null === $line->start ? $line->continued($context, $piece) : $line->started($context, $line->start.$piece);
        }

        return $line;
    }

    private function started(HashContext $context, string $start): self
    {
        if (!str_ends_with($start, "\n") && strlen($start) < max(array_map(strlen(...), self::NO_CONTENT))) {
            return new self($start, false, '', false);
        }

        $header = array_any(self::NO_CONTENT, static fn (string $prefix): bool => str_starts_with($start, $prefix));

        return new self(null, $header, '', false)->continued($context, $start);
    }

    private function continued(HashContext $context, string $piece): self
    {
        $ended = str_ends_with($piece, "\n");

        if ($this->header) {
            return $ended ? self::begun() : $this;
        }

        $kept = ($this->hashing ? '' : $this->kept).preg_replace('/\s+/', '', $piece);
        $hashing = $this->hashing || strlen($kept) > 1 || ($ended && !in_array($kept, self::BLANK, true));

        if ($hashing) {
            hash_update($context, $ended ? $kept."\n" : $kept);
        }

        return $ended ? self::begun() : new self(null, false, $hashing ? '' : $kept, $hashing);
    }
}
