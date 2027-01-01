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
     * @param array<string, array<string, ShownContent>> $shown
     * @param array<string, string>                      $mergedHeads
     * @param array<string, string>                      $names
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
            $shown[$head] = array_column(array_map(static fn (PayloadFields $entry): array => [$entry->text('decision') ?? '', ShownContent::of($entry)], $reading->each('decisions')), 1, 0);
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

    // The head this one merges main into, or null when it is no such merge, when it shows nothing for the owner, or when it shows something the merged head did not, because main can rename a file the head changed into a protected path and nobody was asked about that.
    public function headKeptBy(string $head): ?string
    {
        $merged = $this->mergedHeads[$head] ?? null;
        $shown = $this->shown[$head] ?? [];

        if (null === $merged || [] === $shown) {
            return null;
        }

        return array_all($shown, fn (ShownContent $content): bool => array_any($this->shown[$merged] ?? [], $content->isWithin(...))) ? $merged : null;
    }

    // Every head that merges main into the same first head, or is that head, and shows a part of what this one shows, because the owner's word on one of them is about the same change whatever digest or name each merge gave it. Also for a head main was merged into, because an answer on that merge ends its approval too. None for a head without such a merge.
    /**
     * @return list<string>
     */
    public function headsOfTheSameChangeAs(string $head): array
    {
        return isset($this->mergedHeads[$head]) || in_array($head, $this->mergedHeads, true) ? $this->headsSharing($head, $this->shown[$head] ?? []) : [];
    }

    // Every head that shows a part of the decision and comes from the same first head as one that shows all of it, because a merge that shows less has the decision under another name.
    /**
     * @return list<string>
     */
    public function headsWithAPartOf(string $decision): array
    {
        $whole = array_map(fn (array $shown): array => array_filter($shown, fn (string $digest): bool => $decision === $this->nameOf($digest), ARRAY_FILTER_USE_KEY), $this->shown);

        return array_values(array_unique(array_merge(...array_map($this->headsSharing(...), array_keys($whole), array_values($whole)))));
    }

    /**
     * @param array<string, ShownContent> $contents
     *
     * @return list<string>
     */
    private function headsSharing(string $head, array $contents): array
    {
        if ([] === $contents) {
            return [];
        }

        $first = $this->firstHeadOf($head);
        $sharing = array_filter($this->shown, static fn (array $shown): bool => array_any($shown, static fn (ShownContent $content): bool => array_any($contents, $content->mayShareWith(...))));

        return array_values(array_filter(array_keys($sharing), fn (string $other): bool => $first === $this->firstHeadOf($other)));
    }

    private function firstHeadOf(string $head): string
    {
        while (isset($this->mergedHeads[$head])) {
            $head = $this->mergedHeads[$head];
        }

        return $head;
    }

    // Joined as groups and not followed from head to head, because main can take a change back, and the digests of two merges then name each other. Only what shows exactly the same, because an answer on a merge that shows less would otherwise count for the head that shows more.
    /**
     * @param array<string, array<string, ShownContent>> $shown
     * @param array<string, string>                      $mergedHeads
     *
     * @return array<string, string>
     */
    private static function namesIn(array $shown, array $mergedHeads): array
    {
        $names = [];

        foreach ($mergedHeads as $head => $merged) {
            foreach ($shown[$head] as $decision => $content) {
                $kept = array_find_key($shown[$merged] ?? [], $content->isSameAs(...)) ?? $decision;
                [$from, $to] = [$names[$decision] ?? $decision, $names[$kept] ?? $kept];
                $names = [...array_map(static fn (string $name): string => $name === $from ? $to : $name, $names), $from => $to, $decision => $to];
            }
        }

        return $names;
    }
}
