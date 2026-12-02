<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

final readonly class CommandDefinitions
{
    /**
     * @param list<array<mixed>> $listings
     *
     * @return array<array-key, array{class: string, tags: array<mixed>}>|null
     */
    public static function mergedFrom(array $listings): ?array
    {
        $merged = [];

        foreach ($listings as $listing) {
            $definitions = self::definitionsIn($listing);

            if (null === $definitions) {
                return null;
            }

            $merged += $definitions;
        }

        return $merged;
    }

    /**
     * @param array<mixed> $listing
     *
     * @return array<array-key, array{class: string, tags: array<mixed>}>|null
     */
    private static function definitionsIn(array $listing): ?array
    {
        $definitions = $listing['definitions'] ?? null;

        if (!is_array($definitions)) {
            return null;
        }

        $read = [];

        foreach ($definitions as $id => $definition) {
            if (!is_array($definition) || !is_string($definition['class'] ?? null) || '' === $definition['class'] || !is_array($definition['tags'] ?? null) || !self::commandsAreReadableIn($definition['tags'])) {
                return null;
            }

            $read[$id] = ['class' => $definition['class'], 'tags' => $definition['tags']];
        }

        return $read;
    }

    /**
     * @param array<mixed> $tags
     */
    private static function commandsAreReadableIn(array $tags): bool
    {
        foreach ($tags as $tag) {
            $command = is_array($tag) && is_array($tag['parameters'] ?? null) && 'console.command' === ($tag['name'] ?? null) ? ($tag['parameters']['command'] ?? null) : null;

            // Because a command name that is no string or number cannot be compared with the attribute, the listing is unreadable and the gate fails closed.
            if (null !== $command && !is_string($command) && !is_int($command) && !is_float($command)) {
                return false;
            }
        }

        return true;
    }
}
