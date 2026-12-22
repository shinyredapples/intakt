<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

final readonly class PatchedFile
{
    private const array PROSE_EXTENSIONS = ['md', 'txt'];

    /**
     * @param list<ChangeBlock> $blocks
     * @param list<string>      $enclosing
     */
    public function __construct(
        public string $path,
        public array $blocks,
        public array $enclosing = [],
    ) {
    }

    // Whatever its folder, because the size contract counts every Markdown or plain-text file as prose (docs/design/05-architecture/07-reviews.md).
    public function isProse(): bool
    {
        return in_array(strtolower(pathinfo($this->path, PATHINFO_EXTENSION)), self::PROSE_EXTENSIONS, true);
    }

    // The move check covers text files under docs/ only, because a moved line of code can change behavior through what surrounds it.
    public function canHoldMovedText(): bool
    {
        return $this->isProse() && str_starts_with($this->path, 'docs/');
    }

    /**
     * @param list<ChangeBlock> $blocks
     */
    public function withBlocks(array $blocks): self
    {
        return new self($this->path, $blocks);
    }
}
