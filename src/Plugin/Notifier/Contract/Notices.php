<?php

declare(strict_types=1);

namespace Intakt\Plugin\Notifier\Contract;

interface Notices
{
    // Null when nothing was pushed, because the notice is not the owner's, its key already has a confirmed delivery, or another sender holds it right now.
    public function send(Notice $notice): ?Delivery;
}
