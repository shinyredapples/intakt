<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\UseCase\CheckTierClis;

enum InProcessCaller: string
{
    case Judge = 'the judge';
    case Escalation = 'the escalation review';
    case Reviewer = 'a Code reviewer';
}
