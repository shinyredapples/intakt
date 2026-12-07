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

// Every attempt is a ledger row keyed by the notice, so an item notifies once per state, a failed push is tried again by the next send, and a confirmed one never is.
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
        if ($this->ledger->newestOfKindAbout(LedgerEventKind::NoticeDelivered, $notice->key()) instanceof RecordedEvent) {
            return null;
        }

        $delivery = $this->notifier->deliver($notice);
        $this->recorded($notice, $delivery);

        return $delivery;
    }

    // Logged, not raised, because the push already happened and the step that raised the notice must go on; an unrecorded confirmed push may be sent once more.
    private function recorded(Notice $notice, Delivery $delivery): void
    {
        $fields = ['project' => $notice->project, 'item' => $notice->item, 'kind' => $notice->kind->value, 'notifier' => $delivery->notifier];
        $kind = $delivery->confirmed() ? LedgerEventKind::NoticeDelivered : LedgerEventKind::NoticeDeliveryFailed;

        if (!$delivery->confirmed()) {
            $fields['reason'] = $delivery->failure;
        }

        $payload = json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent($kind, $payload, $notice->key()));

        if (!$appended->succeeded()) {
            $this->logger->warning(sprintf('The delivery of notice %s of %s through %s was not recorded: %s', $notice->item, $notice->project, $delivery->notifier, $appended->failure));
        }
    }
}
