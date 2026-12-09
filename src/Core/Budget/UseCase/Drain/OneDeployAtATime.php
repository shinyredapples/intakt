<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class OneDeployAtATime extends RuntimeException implements ReportableFailure
{
}
