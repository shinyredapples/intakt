<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

// Read from Intakt's stored state and never from a status label, because the label is only its mirror and any writer can set one.
enum Holder: string
{
    // A build parked on a question, which the Maintainer's hand-over sessions answer.
    case Session = 'session';
    // A pull request of the task whose latest review round waits on the people on it.
    case Person = 'person';
}
