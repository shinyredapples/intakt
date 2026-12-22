<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// Every run listed once by its length, because searching the text again for each run without a partner takes quadratic time on a long text of unpaired backticks.
final class BacktickRuns
{
    /**
     * @param array<int, list<int>> $startsByLength the last run first, so a run already passed is dropped from the end
     */
    private function __construct(
        private array $startsByLength,
    ) {
    }

    public static function in(string $text): self
    {
        $startsByLength = [];

        for ($at = strcspn($text, '`'); $at < strlen($text); $at += strcspn($text, '`', $at)) {
            $length = strspn($text, '`', $at);
            $startsByLength[$length][] = $at;
            $at += $length;
        }

        return new self(array_map(array_reverse(...), $startsByLength));
    }

    // A code span closes only with a run of the same length (https://spec.commonmark.org/0.31.2/#code-spans).
    public function endOfSpan(InlinePart $opener): ?int
    {
        $length = strlen($opener->text);

        while (null !== $start = array_last($this->startsByLength[$length] ?? [])) {
            if ($start >= $opener->end()) {
                return $start + $length;
            }

            array_pop($this->startsByLength[$length]);
        }

        return null;
    }
}
