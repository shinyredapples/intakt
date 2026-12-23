<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

// Holds the reason a head did not boot while main booted, because the ledger line and the send-back show it; the reason arrives already redacted from BootResults.
final readonly class FailedBoot
{
    // Written as the cause of the head_red line, so a reader tells a head that does not boot from red CI.
    public const string CAUSE = 'boot_failed';

    // As bin/instance words a hung boot whose server printed nothing; it is compared whole, because a server that exited, or one that logged anything, gave a definite answer that a second boot would only repeat (issue #5401).
    private const string EMPTY_LOG_TIMEOUT = 'no answer within 30 seconds: the server log is empty';

    public function __construct(public string $reason)
    {
    }

    public function isEmptyLogTimeout(): bool
    {
        return self::EMPTY_LOG_TIMEOUT === $this->reason;
    }

    // Both reasons, so whoever receives the head sees that it was tried twice and what the second try said.
    public function notRecoveredBecause(string $why): self
    {
        return new self(sprintf('%s; its one retry did not recover it: %s', $this->reason, $why));
    }
}
