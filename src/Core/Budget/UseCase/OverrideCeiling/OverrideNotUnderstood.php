<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\OverrideCeiling;

use Intakt\Core\Platform\Contract\ReportableFailure;
use InvalidArgumentException;

final class OverrideNotUnderstood extends InvalidArgumentException implements ReportableFailure
{
    public static function because(string $value, string $rule): self
    {
        return new self(sprintf('"%s" is not understood: %s; nothing was recorded.', $value, $rule));
    }
}
