<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// Where the line just read stands in the gate step's job log.
enum GateStepPlace: string
{
    case OutsideTheGateStep = 'outside';
    case InAStepHeader = 'header';
    case InTheGateStep = 'gate-step';
    case PastTheNextStepsHeader = 'past-next-header';
}
