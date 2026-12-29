<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// Reportable, because it names what the owner has to mend, and a build that meets it ends at its build job step instead of crashing.
final class CodexLoginUnusable extends RuntimeException implements ReportableFailure
{
}
