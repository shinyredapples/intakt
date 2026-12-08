<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use InvalidArgumentException;
use Intakt\Core\Platform\Contract\ReportableFailure;

// The owner types both values, so a percent outside the scale or an expiry that has passed fails loudly instead of ending a limit at once or never.
final class CeilingOverrideRefused extends InvalidArgumentException implements ReportableFailure
{
    public static function percent(float $percent): self
    {
        return new self(sprintf('A ceiling of %s percent is not between 0 and 100.', var_export($percent, true)));
    }

    public static function expiry(): self
    {
        return new self('An override must end in the future.');
    }
}
