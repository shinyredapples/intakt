<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

// Read from Intakt's stored state and never from a status label, because the label is only its mirror and any writer can set one. A parked build waits on a session, because the Maintainer's hand-over sessions answer its question; a published review verdict waits on the people on the pull request.
enum Holder: string
{
    case Session = 'session';
    case Person = 'person';
}
