<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// The transition constants of LaneTaskStateMachine take their values from these cases, so the names have one home.
enum LaneTaskTransition: string
{
    case Start = 'start';
    case Park = 'park';
    case Resume = 'resume';
    case Push = 'push';
    case Fail = 'fail';
    case SendBack = 'send_back';
}
