<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeTooLargeToRead;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One for all of a change's reads, because a small patch can stand for huge blobs and many small files add up; counted while git prints, so what is refused was never in memory whole.
#[Exclude]
final class ReadAllowance
{
    private int $left;

    public function __construct(private readonly CommitRange $commits, private readonly int $mostBytes)
    {
        $this->left = $mostBytes;
    }

    /**
     * @param iterable<string> $pieces
     *
     * @throws ForgeReadFailed
     */
    public function textOf(iterable $pieces): string
    {
        $text = '';
        foreach ($pieces as $piece) {
            $this->left -= strlen($piece);
            if (0 > $this->left) {
                throw new ForgeReadFailed(sprintf('The change from %s to %s is too large to read.', $this->commits->base->hash, $this->commits->head->hash), 0, new ChangeTooLargeToRead($this->commits->base, $this->mostBytes));
            }

            $text .= $piece;
        }

        return $text;
    }
}
