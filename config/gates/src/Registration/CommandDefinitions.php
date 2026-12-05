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
            if (!is_array($definition) || !is_string($definition['class'] ?? null) || '' === $definition['class'] || !is_array($definition['tags'] ?? null)) {
                return null;
            }

            $read[$id] = ['class' => $definition['class'], 'tags' => $definition['tags']];
        }

        return $read;
    }
}
