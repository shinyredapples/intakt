<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Paired as GitHub's own parser does and not as CommonMark says: once a run found no partner, a run pairs only with the partner seen last for its length, so of two code spans after a lone backtick the second one is text (https://github.com/github/cmark-gfm/blob/master/src/inlines.c, scan_to_closing_backticks).
#[Exclude]
final class BacktickRuns
{
    public const int LONGEST = 80;

    private int $next = 0;
    private bool $oneFoundNoPartner = false;

    /** @var array<int, int> */
    private array $lastSeenByLength = [];

    /**
     * @param list<array{start: int, length: int}> $runs
     */
    private function __construct(
        private readonly array $runs,
    ) {
    }

    public static function in(string $text): self
    {
        $runs = [];

        for ($at = strcspn($text, '`'); $at < strlen($text); $at += strcspn($text, '`', $at)) {
            $length = strspn($text, '`', $at);
            $runs[] = ['start' => $at, 'length' => $length];
            $at += $length;
        }

        return new self($runs);
    }

    // With the runs already listed, because a text can hold thousands of addresses whose rest is read apart.
    public function readApart(): self
    {
        $apart = new self($this->runs);
        $apart->next = $this->next;

        return $apart;
    }

    public function endOfSpan(InlinePart $opener): ?int
    {
        if (InlinePartKind::Backticks !== $opener->kind) {
            return null;
        }

        $length = strlen($opener->text);

        if ($length > self::LONGEST || ($this->oneFoundNoPartner && ($this->lastSeenByLength[$length] ?? 0) < $opener->end())) {
            return null;
        }

        while (($this->runs[$this->next]['start'] ?? $opener->end()) < $opener->end()) {
            ++$this->next;
        }

        for ($index = $this->next; null !== $run = $this->runs[$index] ?? null; ++$index) {
            $this->lastSeenByLength[$run['length']] = $run['start'];

            if ($length === $run['length']) {
                return $run['start'] + $length;
            }
        }

        $this->oneFoundNoPartner = true;

        return null;
    }
}
