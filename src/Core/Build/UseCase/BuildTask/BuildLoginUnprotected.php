<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class BuildLoginUnprotected extends RuntimeException implements ReportableFailure
{
    public function __construct()
    {
        parent::__construct('Automated builds are switched off: the commands of a build could still use the Claude login it signs in with, though not read it. They start once issue #5877 of Intakt is done.');
    }
}
