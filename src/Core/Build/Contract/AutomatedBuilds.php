<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Two modes and no setting for a real login, because the commands a build runs could read it (#5877).
enum AutomatedBuilds: string
{
    case Refused = 'refused';
    case WithADummyLogin = 'with_a_dummy_login';
}
