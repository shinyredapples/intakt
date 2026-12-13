<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Watcher\Contract\HeadPendingCause;

// One pull request's watcher lines walked newest first, keeping the positions LedgerFailingHeads and LedgerWaitingHeads need to show it as the whole history would: each kept run starts after a kept line that ends the run before it, so no older line of the pull request can change what the readers make of it.
final readonly class HeadBannerChain
{
    /**
     * @param list<int> $kept
     */
    private function __construct(
        public string $project,
        public int $newest,
        private LedgerEventKind $newestKind,
        private HeadBannerSeek $seek,
        private ?string $head,
        private int $from,
        private array $kept,
    ) {
    }

    // A newest line that shows no banner keeps nothing, so a settled pull request costs the readers no line; the project is the one the caller found in the payload.
    public static function startedBy(int $at, LedgerEventKind $kind, PayloadFields $payload): self
    {
        $head = $payload->text('head');
        $seek = match (true) {
            LedgerEventKind::HeadFailed === $kind && null !== $head => HeadBannerSeek::HandOver,
            self::notFetched($kind, $payload) => HeadBannerSeek::WaitOnHead,
            default => HeadBannerSeek::Nothing,
        };
        $kept = in_array($kind, LedgerFailingHeads::FAILED, true) || HeadBannerSeek::Nothing !== $seek ? [$at] : [];

        return new self((string) $payload->text('project'), $at, $kind, $seek, $head, $at, $kept);
    }

    public function failsNow(): bool
    {
        return in_array($this->newestKind, LedgerFailingHeads::FAILED, true);
    }

    public function isOpen(): bool
    {
        return HeadBannerSeek::Nothing !== $this->seek;
    }

    public function withOlder(int $at, LedgerEventKind $kind, PayloadFields $payload): self
    {
        return match ($this->seek) {
            HeadBannerSeek::HandOver => $this->handOverSought($at, $kind, $payload->text('head')),
            HeadBannerSeek::WaitOnHead => $this->waitOnHeadSought($at, $kind, $payload),
            HeadBannerSeek::WaitRun => $this->waitRunSought($at, $kind, $payload),
            HeadBannerSeek::Nothing => $this,
        };
    }

    /**
     * @return list<int>
     */
    public function kept(): array
    {
        return $this->isOpen() && HeadBannerSeek::HandOver !== $this->seek ? [...$this->kept, $this->from] : $this->kept;
    }

    private static function notFetched(LedgerEventKind $kind, PayloadFields $payload): bool
    {
        return LedgerEventKind::HeadPending === $kind && HeadPendingCause::HeadNotFetched->value === $payload->text('cause');
    }

    // Kept at the hand-over, or at the line that breaks the run (another head, none, a round or a closed pull request), because the reader carries a hand-over on through pending and red reads of the same commit and that line alone decides it.
    private function handOverSought(int $at, LedgerEventKind $kind, ?string $head): self
    {
        if ($head === $this->head && LedgerEventKind::HeadHandedOver !== $kind && !in_array($kind, LedgerFailingHeads::ENDED, true)) {
            return $this;
        }

        return clone($this, ['seek' => HeadBannerSeek::Nothing, 'kept' => [...$this->kept, $at]]);
    }

    // The banner's time is the first wait on the newest commit, so the line before it is kept to stop the reader from carrying an older wait on.
    private function waitOnHeadSought(int $at, LedgerEventKind $kind, PayloadFields $payload): self
    {
        $waits = self::notFetched($kind, $payload);

        if ($waits && null !== $this->head && $payload->text('head') === $this->head) {
            return clone($this, ['from' => $at]);
        }

        $kept = [...$this->kept, $this->from, $at];

        return $waits ? clone($this, ['seek' => HeadBannerSeek::WaitRun, 'from' => $at, 'kept' => $kept]) : clone($this, ['seek' => HeadBannerSeek::Nothing, 'kept' => $kept]);
    }

    // The banner's place among the others is the first wait of the run on any commit, so that line and the one that ended the run before it are kept.
    private function waitRunSought(int $at, LedgerEventKind $kind, PayloadFields $payload): self
    {
        if (self::notFetched($kind, $payload)) {
            return clone($this, ['from' => $at]);
        }

        return clone($this, ['seek' => HeadBannerSeek::Nothing, 'kept' => [...$this->kept, $this->from, $at]]);
    }
}
