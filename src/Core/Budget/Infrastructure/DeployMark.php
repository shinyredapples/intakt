<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use JsonException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The drain is null once the owner changed it, because only the deploy's own drain, named by its token, may hold rounds back after the deploy ends.
#[Exclude]
final readonly class DeployMark
{
    public function __construct(
        public ?string $drain,
        public bool $closed,
    ) {
    }

    // Null for anything Intakt did not write, so the reader refuses it instead of taking it for some state.
    public static function parsed(string $raw): ?self
    {
        try {
            $mark = json_decode($raw, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($mark) || !array_key_exists('drain', $mark) || !is_string($mark['drain']) && null !== $mark['drain'] || !is_bool($mark['closed'] ?? null)) {
            return null;
        }

        return new self($mark['drain'], $mark['closed']);
    }
}
