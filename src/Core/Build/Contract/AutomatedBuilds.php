<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Two modes and no setting for a real login, because what a build's commands may do through the job's login gateway is not limited yet (#5877).
enum AutomatedBuilds: string
{
    case Refused = 'refused';
    case WithADummyLogin = 'with_a_dummy_login';
}
