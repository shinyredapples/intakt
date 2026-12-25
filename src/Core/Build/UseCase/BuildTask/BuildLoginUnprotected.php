<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class BuildLoginUnprotected extends RuntimeException implements ReportableFailure
{
    public function __construct()
    {
        parent::__construct('Automated builds are switched off: the commands of a build could read the Claude login it signs in with. They start once issue #5877 of Intakt keeps the login from them.');
    }
}
