<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// What showed that a counted approval read the change, so a reader can tell a read of the checkout from a citation of the diff; set only by plain code from the job's or the call's own events, never by a model's answer.
enum ApprovalProof: string
{
    case CheckoutRead = 'checkout-read';
    case ChangeCited = 'change-cited';

    public function inWords(): string
    {
        return match ($this) {
            self::CheckoutRead => 'read the checkout',
            self::ChangeCited => 'cited the change',
        };
    }
}
