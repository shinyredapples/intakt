<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Two modes and no setting for a real login, because no real login has been tried through the job's login gateway and a build's commands can still spend the account there (#5877).
enum AutomatedBuilds: string
{
    case Refused = 'refused';
    case WithADummyLogin = 'with_a_dummy_login';
}
