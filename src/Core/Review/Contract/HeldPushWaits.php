<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;

// The held CI changes that wait for the owner's push approval, written by the forge that asks and read by the count of the owner's places, because the count runs under a lock and must not read the forge: docs/design/05-architecture/08-merge.md
final readonly class HeldPushWaits
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // One per issue, because a task has one change and a revised commit replaces the one asked about before it. An end that names another commit than the one that waits is late and frees nothing.
    /**
     * @return list<HeldPush>
     */
    public function standing(): array
    {
        $standing = [];
        foreach ($this->ledger->readOfKinds(LedgerEventKind::PushApprovalAsked, LedgerEventKind::PushApprovalEnded) as $line) {
            $fields = PayloadFields::of($line);
            $push = new HeldPush($fields->text('project') ?? '', $fields->number('issue') ?? 0, $fields->text('head') ?? '');
            // The number first, so no project name can end where the number begins.
            $issue = $push->issue.' '.$push->project;

            if (LedgerEventKind::PushApprovalAsked === $line->event->kind) {
                $standing[$issue] = $push;
            } elseif (($standing[$issue] ?? null)?->commit === $push->commit) {
                unset($standing[$issue]);
            }
        }

        return array_values($standing);
    }

    public function of(string $project, int $issue): ?HeldPush
    {
        return array_find($this->standing(), static fn (HeldPush $push): bool => $project === $push->project && $issue === $push->issue);
    }

    /**
     * @throws HeldPushNotRecorded
     */
    public function begin(HeldPush $push): void
    {
        if (!$this->isStanding($push)) {
            $this->record(LedgerEventKind::PushApprovalAsked, $push);
        }
    }

    // Nothing for a push that does not wait, so a caller need not know whether it did.
    /**
     * @throws HeldPushNotRecorded
     */
    public function end(HeldPush $push): void
    {
        if ($this->isStanding($push)) {
            $this->record(LedgerEventKind::PushApprovalEnded, $push);
        }
    }

    private function isStanding(HeldPush $push): bool
    {
        return $this->of($push->project, $push->issue)?->commit === $push->commit;
    }

    /**
     * @throws HeldPushNotRecorded
     */
    private function record(LedgerEventKind $kind, HeldPush $push): void
    {
        $payload = json_encode(['project' => $push->project, 'issue' => $push->issue, 'head' => $push->commit], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent($kind, $payload));

        if (!$appended->succeeded()) {
            throw HeldPushNotRecorded::of($push, (string) $appended->failure);
        }
    }
}
