<?php

declare(strict_types=1);

namespace Intakt\Plugin\Notifier\Infrastructure;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\Notifier\Contract\Delivery;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Contract\Notices;
use Intakt\Plugin\Notifier\Contract\Notifier;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Lock\LockFactory;

// Every attempt is recorded before the push and its result after it, both keyed by the notice, so an item notifies at most once per state, a recorded failure is tried again by the next send, and a confirmed or unrecorded push never is.
#[AsAlias(Notices::class)]
final readonly class LedgerNotices implements Notices
{
    public function __construct(
        private Ledger $ledger,
        private Notifier $notifier,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    // Under one lock per notice, taken without waiting, because two senders that both read no confirmed delivery would push the same notice twice.
    public function send(Notice $notice): ?Delivery
    {
        if (NoticeKind::Owner !== $notice->kind) {
            return null;
        }

        $lock = $this->locks->createLock('notice-lock-'.$notice->key());

        if (!$lock->acquire()) {
            return null;
        }

        try {
            return $this->pushedOnce($notice);
        } finally {
            $lock->release();
        }
    }

    private function pushedOnce(Notice $notice): ?Delivery
    {
        if (!$this->mayPush($notice)) {
            return null;
        }

        $attempt = (string) (iterator_count($this->ledger->readOfKindAbout(LedgerEventKind::NoticeSending, $notice->key())) + 1);
        $started = $this->append(LedgerEventKind::NoticeSending, $notice, ['attempt' => $attempt]);

        if (null !== $started) {
            $this->logger->warning(sprintf('Notice %s of %s was not pushed, because its attempt was not recorded: %s', $notice->item, $notice->project, $started));

            return null;
        }

        $delivery = $this->notifier->deliver($notice);
        $this->recorded($notice, $attempt, $delivery);

        return $delivery;
    }

    // The newest attempt counts as pushed unless a failure names that attempt, because its delivery row may be the one the ledger refused, and pushing again would wake the owner twice for one state. Matched by attempt, not by counting rows, because a failure recorded before attempts were recorded answers no attempt and must not hide a newer one.
    private function mayPush(Notice $notice): bool
    {
        if ($this->ledger->newestOfKindAbout(LedgerEventKind::NoticeDelivered, $notice->key()) instanceof RecordedEvent) {
            return false;
        }

        $newest = $this->ledger->newestOfKindAbout(LedgerEventKind::NoticeSending, $notice->key());

        if (!$newest instanceof RecordedEvent) {
            return true;
        }

        $attempt = $this->attemptOf($newest);
        $failures = [...$this->ledger->readOfKindAbout(LedgerEventKind::NoticeDeliveryFailed, $notice->key())];

        // Rows written before attempts were numbered pair up by count, because neither side names the other, and each such push whose failure was recorded may be tried again.
        if (null === $attempt) {
            return $this->unnumbered($failures) >= $this->unnumbered([...$this->ledger->readOfKindAbout(LedgerEventKind::NoticeSending, $notice->key())]);
        }

        foreach ($failures as $failure) {
            if ($this->attemptOf($failure) === $attempt) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<RecordedEvent> $rows
     */
    private function unnumbered(array $rows): int
    {
        return count(array_filter($rows, fn (RecordedEvent $row): bool => null === $this->attemptOf($row)));
    }

    private function attemptOf(RecordedEvent $recorded): ?string
    {
        $payload = json_decode($recorded->event->payload, true);
        $attempt = is_array($payload) ? ($payload['attempt'] ?? null) : null;

        return is_string($attempt) ? $attempt : null;
    }

    /**
     * @param array<string, ?string> $fields
     */
    private function append(LedgerEventKind $kind, Notice $notice, array $fields): ?string
    {
        $payload = json_encode(['project' => $notice->project, 'item' => $notice->item, 'kind' => $notice->kind->value, ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent($kind, $payload, $notice->key()));

        return $appended->succeeded() ? null : (string) $appended->failure;
    }

    // Logged, not raised, because the push already happened and the step that raised the notice must go on; the attempt row already keeps the notice from being pushed again.
    private function recorded(Notice $notice, string $attempt, Delivery $delivery): void
    {
        $fields = ['attempt' => $attempt, 'notifier' => $delivery->notifier];
        $kind = $delivery->confirmed() ? LedgerEventKind::NoticeDelivered : LedgerEventKind::NoticeDeliveryFailed;

        if (!$delivery->confirmed()) {
            $fields['reason'] = $delivery->failure;
        }

        $failure = $this->append($kind, $notice, $fields);

        if (null !== $failure) {
            $this->logger->warning(sprintf('The delivery of notice %s of %s through %s was not recorded: %s', $notice->item, $notice->project, $delivery->notifier, $failure));
        }
    }
}
