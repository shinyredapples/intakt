<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Platform\Contract\Redaction;

// What one decision of a head puts before the owner: its kind and each path, floor and finding, because a clean merge of main can give the same content another digest and the same kind another path.
final readonly class ShownContent
{
    // Looked for too, because the ledger writes it for any bytes that are not UTF-8.
    private const string SUBSTITUTED = "\u{FFFD}";

    /**
     * @param array<string, int> $counts
     */
    private function __construct(
        private string $kind,
        private array $counts,
        private ?string $hiddenIn,
    ) {
    }

    // Counted and not only listed, because lines from before a hidden name was marked can hold two paths that read alike.
    public static function of(PayloadFields $entry): self
    {
        $decision = $entry->text('decision') ?? '';
        $shown = [
            ...array_map(static fn (PayloadFields $path): array => ['path', $path->text('path')], $entry->each('paths')),
            ...array_map(static fn (PayloadFields $finding): array => ['finding', $finding->text('subject'), $finding->text('reason')], $entry->each('findings')),
            ...array_merge(...array_map(static fn (PayloadFields $hit): array => array_map(static fn (PayloadFields $on): array => ['floor', $hit->text('path'), $on->text('floor')], $hit->each('floors')), $entry->each('floors'))),
        ];
        // Only the digest still tells two hidden names apart, so a decision that hides one is the same only under the same digest. Also one without the mark that reads as if it hid one, because a line from before the mark looks like a name that is spelled so.
        $hiddenIn = $entry->has('hidden') || array_any(array_merge(...$shown), self::readsAsHidden(...)) ? $decision : null;

        // The kind is everything before the digest. Each part is encoded as a list, so no path can end where a floor or a reason begins.
        return new self(substr($decision, 0, (int) strrpos($decision, ':')), array_count_values(array_map(static fn (array $part): string => json_encode([$hiddenIn, ...$part], JSON_THROW_ON_ERROR), $shown)), $hiddenIn);
    }

    public function isWithin(self $seen): bool
    {
        return $this->kind === $seen->kind && array_all($this->counts, static fn (int $count, string $part): bool => $count <= ($seen->counts[$part] ?? 0));
    }

    public function isSameAs(self $other): bool
    {
        return $this->isWithin($other) && $other->isWithin($this);
    }

    // Also when one of them hides a name or lists none, because nobody can tell then which path the owner answered about.
    public function mayShareWith(self $other): bool
    {
        return $this->kind === $other->kind
            && ($this->isVague() || $other->isVague() || [] !== array_intersect_key($this->counts, $other->counts));
    }

    private function isVague(): bool
    {
        return null !== $this->hiddenIn || [] === $this->counts;
    }

    private static function readsAsHidden(?string $text): bool
    {
        return null !== $text && (str_contains($text, Redaction::MARKER) || str_contains($text, self::SUBSTITUTED));
    }
}
