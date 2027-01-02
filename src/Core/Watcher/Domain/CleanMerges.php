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

    // One name for every digest two heads of a merge show for the same content, so a send-back or a withdrawal given under one counts under all of them. Never for an approval, because heads that share a name can change different things.
    public function nameOf(string $decision): string
    {
        return $this->names[$decision] ?? $decision;
    }

    // Each digest under which an approval or a question of this head's decision can have been given: its own, and those of the heads main was merged into, while each shows the same. Only back from a merge and never on to one, because what the owner approved on a merge can be less than the head under it changes.
    /**
     * @return non-empty-list<string>
     */
    public function digestsOf(string $head, string $decision): array
    {
        $digests = [$decision];

        foreach (array_slice($this->rowOf($head), 1) as $merged) {
            $content = $this->shown[$head][array_last($digests)] ?? null;
            $same = $content instanceof ShownContent ? array_find_key($this->shown[$merged] ?? [], $content->isSameAs(...)) : null;

            if (null === $same) {
                break;
            }

            $digests[] = $same;
            $head = $merged;
        }

        return $digests;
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

    // Every head of the same change as this one that shows a part of what it shows, because the owner's word on one of them is about the same change whatever digest or name each merge gave it. Also for a head main was merged into, and for one that shares a decision with such a head, because an answer on that merge ends its approval too. None while the pull request has no such merge.
    /**
     * @return list<string>
     */
    public function headsOfTheSameChangeAs(string $head): array
    {
        return [] === $this->mergedHeads ? [] : $this->headsSharing([$head], array_values($this->shown[$head] ?? []));
    }

    // Every other head tied to this one by clean merges alone, whatever each shows, because a send-back of one that shows the owner nothing still ends the reviews the others keep.
    /**
     * @return list<string>
     */
    public function headsTiedTo(string $head): array
    {
        $row = $this->rowOf($head);

        return array_values(array_filter(array_keys($this->shown), fn (string $other): bool => $other !== $head && [] !== array_intersect($this->rowOf($other), $row)));
    }

    // Whether a head shows all that another one does, because the owner's word on a part says nothing about the rest.
    public function showsAllOf(string $head, string $other): bool
    {
        return array_all($this->shown[$other] ?? [], fn (ShownContent $content): bool => array_any($this->shown[$head] ?? [], $content->isWithin(...)));
    }

    // Every head of the same change as one that shows all of the decision, when it shows a part of it, because a merge that shows less has the decision under another name.
    /**
     * @return list<string>
     */
    public function headsWithAPartOf(string $decision): array
    {
        $name = $this->nameOf($decision);
        $whole = array_filter(array_map(fn (array $shown): array => array_filter($shown, fn (string $digest): bool => $name === $this->nameOf($digest), ARRAY_FILTER_USE_KEY), $this->shown));

        return $this->headsSharing(array_keys($whole), array_merge(...array_map(array_values(...), array_values($whole))));
    }

    // Of the same change are two heads whose rows of merges meet, and two whose rows show one decision of these contents under one name, because main can be merged into a rework that kept the decision as well as into the approved head.
    /**
     * @param list<string>       $heads
     * @param list<ShownContent> $contents
     *
     * @return list<string>
     */
    private function headsSharing(array $heads, array $contents): array
    {
        $row = array_merge(...array_map($this->rowOf(...), $heads));
        $names = $this->namesAlong($row, $contents);

        return array_values(array_filter(
            array_keys(array_filter($this->shown, static fn (array $shown): bool => self::showsAPartOf($contents, $shown))),
            fn (string $other): bool => [] !== array_intersect($this->rowOf($other), $row) || [] !== array_intersect($this->namesAlong($this->rowOf($other), $contents), $names),
        ));
    }

    /**
     * @return non-empty-list<string>
     */
    private function rowOf(string $head): array
    {
        $row = [$head];

        while (null !== $merged = $this->mergedHeads[array_last($row)] ?? null) {
            $row[] = $merged;
        }

        return $row;
    }

    // Only of the decisions that share these contents, because two heads that agree on another decision are not the same change for this one.
    /**
     * @param list<string>       $row
     * @param list<ShownContent> $contents
     *
     * @return list<string>
     */
    private function namesAlong(array $row, array $contents): array
    {
        $shown = array_merge(...array_map(fn (string $head): array => $this->shown[$head] ?? [], $row));

        return array_map($this->nameOf(...), array_keys(array_filter($shown, static fn (ShownContent $content): bool => array_any($contents, $content->mayShareWith(...)))));
    }

    /**
     * @param list<ShownContent>          $contents
     * @param array<string, ShownContent> $shown
     */
    private static function showsAPartOf(array $contents, array $shown): bool
    {
        return array_any($shown, static fn (ShownContent $content): bool => array_any($contents, $content->mayShareWith(...)));
    }

    // Joined as groups and not followed from head to head, because main can take a change back, and the digests of two merges then name each other. Only what shows exactly the same, because an answer on a merge that shows less would otherwise end what stands on a head that shows more by name alone.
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
