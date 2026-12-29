<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Contract;

use JsonException;

// Only typed fields leave the module, so no reader elsewhere holds the decoded map, and an unreadable payload has no fields, because a ledger row is never rewritten and one bad row must not take a page down.
final readonly class PayloadFields
{
    /**
     * @param array<string, mixed> $fields
     */
    private function __construct(private array $fields)
    {
    }

    public static function of(RecordedEvent $recorded): self
    {
        try {
            $payload = json_decode($recorded->event->payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new self([]);
        }

        return new self(is_array($payload) ? array_filter($payload, is_string(...), ARRAY_FILTER_USE_KEY) : []);
    }

    public function text(string $field): ?string
    {
        $value = $this->fields[$field] ?? null;

        return is_string($value) ? $value : null;
    }

    public function number(string $field): ?int
    {
        $value = $this->fields[$field] ?? null;

        return is_int($value) ? $value : null;
    }

    // No fields for a value that is not an object, so a reader of a nested record handles a malformed one like a missing one.
    public function within(string $field): self
    {
        $value = $this->fields[$field] ?? null;

        return new self(is_array($value) ? array_filter($value, is_string(...), ARRAY_FILTER_USE_KEY) : []);
    }

    // An entry that is not an object keeps its place without fields, because a reader that counts the entries must notice it.
    /**
     * @return list<self>
     */
    public function each(string $field): array
    {
        $value = $this->fields[$field] ?? null;

        return is_array($value) && array_is_list($value) ? array_map(static fn (mixed $entry): self => new self(is_array($entry) ? array_filter($entry, is_string(...), ARRAY_FILTER_USE_KEY) : []), $value) : [];
    }

    // Unlike lacks(), a field written as null is present, because some rows tell an explicit null apart from a field written before it existed.
    public function has(string $field): bool
    {
        return array_key_exists($field, $this->fields);
    }

    public function lacks(string $field): bool
    {
        return null === ($this->fields[$field] ?? null);
    }
}
