<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// Which heads of a pull request are another head with main merged in cleanly, as their readings recorded it. Such a merge keeps the owner's decisions, but it can give the same change another digest, because the digest covers main's side of each file too.
final readonly class CleanMerges
{
    /**
     * @param array<string, list<string>> $shown
     * @param array<string, string>       $mergedHeads
     * @param array<string, string>       $names
     */
    private function __construct(
        private array $shown,
        private array $mergedHeads,
        private array $names,
    ) {
    }

    /**
     * @param list<RecordedEvent> $lines
     */
    public static function in(array $lines): self
    {
        $shown = [];
        $mergedHeads = [];

        foreach ($lines as $line) {
            if (LedgerEventKind::OwnerDecisionsShown !== $line->event->kind) {
                continue;
            }

            $reading = PayloadFields::of($line);
            $head = $reading->text('head') ?? '';
            $shown[$head] = array_map(static fn (PayloadFields $entry): string => $entry->text('decision') ?? '', $reading->each('decisions'));
            // Kept over a later reading without it, because a dependency bot's head is recorded a second time with its author alone.
            $mergedHeads[$head] = $reading->text('clean_merge_of') ?? $mergedHeads[$head] ?? null;
        }

        $mergedHeads = array_filter($mergedHeads, static fn (?string $merged): bool => null !== $merged);

        return new self($shown, $mergedHeads, self::namesIn($shown, $mergedHeads));
    }

    // One name for every digest of the same decision, so an answer given under one counts under all of them.
    public function nameOf(string $decision): string
    {
        return $this->names[$decision] ?? $decision;
    }

    // The head this one merges main into, or null when it is no such merge, when it shows nothing for the owner, or when it shows a kind of decision the merged head did not, because main can move a file the head changed into a protected path and nobody was asked about that.
    public function headKeptBy(string $head): ?string
    {
        $merged = $this->mergedHeads[$head] ?? null;
        $kinds = array_map(self::kindOf(...), $this->shown[$head] ?? []);

        if (null === $merged || [] === $kinds) {
            return null;
        }

        return [] === array_diff($kinds, array_map(self::kindOf(...), $this->shown[$merged] ?? [])) ? $merged : null;
    }

    // Joined as groups and not followed from head to head, because main can take a change back, and the digests of two merges then name each other.
    /**
     * @param array<string, list<string>> $shown
     * @param array<string, string>       $mergedHeads
     *
     * @return array<string, string>
     */
    private static function namesIn(array $shown, array $mergedHeads): array
    {
        $names = [];

        foreach ($mergedHeads as $head => $merged) {
            $before = array_column(array_map(static fn (string $decision): array => [self::kindOf($decision), $decision], $shown[$merged] ?? []), 1, 0);

            foreach ($shown[$head] as $decision) {
                $kept = $before[self::kindOf($decision)] ?? $decision;
                [$from, $to] = [$names[$decision] ?? $decision, $names[$kept] ?? $kept];
                $names = [...array_map(static fn (string $name): string => $name === $from ? $to : $name, $names), $from => $to, $decision => $to];
            }
        }

        return $names;
    }

    // Everything before the digest, because a head shows at most one decision of each kind.
    private static function kindOf(string $decision): string
    {
        return substr($decision, 0, (int) strrpos($decision, ':'));
    }
}
