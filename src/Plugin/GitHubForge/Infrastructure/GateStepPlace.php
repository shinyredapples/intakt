<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// Named places instead of flags, because a header in the gate step's completion second decides only at its `##[endgroup]` whether it ends the step.
enum GateStepPlace: string
{
    case OutsideTheGateStep = 'outside';
    case InAStepHeader = 'header';
    case InTheGateStep = 'gate-step';
    case PastTheNextStepsHeader = 'past-next-header';
}
