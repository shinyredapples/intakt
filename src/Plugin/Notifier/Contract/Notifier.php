<?php

declare(strict_types=1);

namespace Intakt\Plugin\Notifier\Contract;

// One implementation per transport (Home Assistant first); a failed push is a failed Delivery, never an exception, because a silent phone must not stop the step that raised the notice.
interface Notifier
{
    public function deliver(Notice $notice): Delivery;
}
