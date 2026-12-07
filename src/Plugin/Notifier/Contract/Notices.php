<?php

declare(strict_types=1);

namespace Intakt\Plugin\Notifier\Contract;

interface Notices
{
    // Null when nothing was pushed, because the notice is not the owner's, its key already had an attempt (delivered, failed or unrecorded), another sender holds it right now, or the ledger refused to record the attempt.
    public function send(Notice $notice): ?Delivery;
}
