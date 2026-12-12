<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// Named places instead of flags, because a header in the gate step's start or completion second decides only at its `##[endgroup]` whether it ends the step.
enum GateStepPlace
{
    case OutsideTheGateStep;
    case InAStepHeader;
    case InAHeaderInTheGateStep;
    case InTheGateStep;
    case PastTheNextStepsHeader;
}
