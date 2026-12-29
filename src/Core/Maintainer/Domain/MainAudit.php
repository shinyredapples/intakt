<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

// Unknown is a state of its own, because an audit that did not run must never read as one that found nothing.
final readonly class MainAudit
{
    /**
     * @param list<Advisory> $advisories
     */
    private function __construct(
        public AuditState $state,
        public array $advisories,
        public ?UnknownCause $cause,
        public string $detail,
    ) {
    }

    public static function found(Advisory ...$advisories): self
    {
        return new self([] === $advisories ? AuditState::NoAdvisories : AuditState::Advisories, array_values($advisories), null, '');
    }

    // The detail goes to the log alone, because it is free text from Composer or the forge.
    public static function unknown(UnknownCause $cause, string $detail): self
    {
        return new self(AuditState::Unknown, [], $cause, $detail);
    }
}
