<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Whether a build may take a login that the commands it runs could read (#5877).
enum AutomatedBuilds: string
{
    case Refused = 'refused';
    case WithADummyLogin = 'with_a_dummy_login';
}
