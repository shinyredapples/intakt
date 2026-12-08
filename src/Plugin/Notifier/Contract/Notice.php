<?php

declare(strict_types=1);

namespace Intakt\Plugin\Notifier\Contract;

// The state names what the owner is asked to act on, so the same item notifies again only when that changes.
final readonly class Notice
{
    public function __construct(
        public NoticeKind $kind,
        public string $project,
        public string $item,
        public string $state,
        public string $message,
    ) {
    }

    // Length-prefixed parts, so no project or item name can make the key of another notice; the message is left out because its wording is no new state.
    public function key(): string
    {
        $parts = [$this->kind->value, $this->project, $this->item, $this->state];

        return 'notice-'.hash('sha256', implode('', array_map(static fn (string $part): string => strlen($part).':'.$part, $parts)));
    }
}
