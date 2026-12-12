<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What CheckSummary knows after a line, because the log streams in once. A header keeps an earlier vouched summary until its `##[endgroup]` tells whether it opens the gate step.
#[Exclude]
final readonly class GateStepReading
{
    public function __construct(
        public GateStepPlace $place = GateStepPlace::OutsideTheGateStep,
        public bool $headerNamesTheCheck = false,
        #[SensitiveParameter] public ?string $pendingSummary = null,
        #[SensitiveParameter] public ?string $vouchedSummary = null,
    ) {
    }

    public function withoutSummaries(): self
    {
        return new self($this->place, $this->headerNamesTheCheck);
    }
}
