<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Serializer\Attribute\Ignore;

// Recorded with the round, because plain code dropped it before the judge, and the reason is all that says why it is on no list; excluded, because the quote check, the declaration check and the stored serializer build it, not the container.
#[Exclude]
final readonly class DroppedFinding
{
    /**
     * @param list<QuoteNearLines> $nearest
     */
    public function __construct(
        public string $id,
        public Severity $severity,
        public string $text,
        public ?string $file,
        public ?int $line,
        public string $reason,
        // Empty by default, because a row written before nearest lines were recorded holds none.
        public array $nearest = [],
        // False by default, because a row written before the gate-gap marker was recorded holds none.
        public bool $gateGap = false,
        // A quote drop by default, because a row written before the declaration check was recorded holds only those.
        public DropKind $kind = DropKind::Quote,
    ) {
    }

    /**
     * @param list<QuoteNearLines> $nearest
     */
    public static function of(Finding $finding, string $reason, array $nearest = []): self
    {
        return new self($finding->id, $finding->severity, $finding->text, $finding->file, $finding->line, $reason, $nearest, $finding->gate_gap);
    }

    // No nearest lines, because the claim names no quote: the head's declaration of the name is what refutes it.
    public static function refuted(Finding $finding, string $reason): self
    {
        return new self($finding->id, $finding->severity, $finding->text, $finding->file, $finding->line, $reason, [], $finding->gate_gap, DropKind::DeclaredName);
    }

    // Ignored, because the stored row holds the kind itself and a second key would only repeat it.
    #[Ignore]
    public function isRefuted(): bool
    {
        return DropKind::DeclaredName === $this->kind;
    }
}
