<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\UseCase\TaskReport;

use Intakt\Core\ReviewerForLoop\Domain\TaskTokens;

// Shared by Intakt's table and the comparison, because one figure must read the same in both.
final readonly class FiguresInWords
{
    public const string NONE = '-';

    /**
     * @param array<string, int> $handOversByCause
     */
    public function causes(array $handOversByCause): string
    {
        return [] === $handOversByCause ? 'none' : implode(', ', array_map(static fn (string $cause, int $count): string => sprintf('%s %d', $cause, $count), array_keys($handOversByCause), $handOversByCause));
    }

    public function tokens(?TaskTokens $tokens): string
    {
        if (!$tokens instanceof TaskTokens) {
            return self::NONE;
        }

        return $tokens->complete ? (string) $tokens->count : 'at least '.$tokens->count;
    }
}
