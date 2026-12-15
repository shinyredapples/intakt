<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\DecideRound;

use Closure;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use LogicException;
use Override;

// Answers every judge call with the given judgement and keeps the request, so a test sees what the judge was asked; what runs meanwhile happens while the call is out, the moment another worker can act.
final class ScriptedDecision implements Vendor
{
    public ?VerdictStepRequest $asked = null;

    public int $calls = 0;

    /**
     * @param ?Closure(): void $meanwhile
     */
    public function __construct(
        private readonly VerdictStepCall $judgement,
        private readonly ?Closure $meanwhile = null,
    ) {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        throw new LogicException('This vendor only judges.');
    }

    #[Override]
    public function verdictStep(string $project, VerdictStepRequest $request): VerdictStepCall
    {
        $this->asked = $request;
        ++$this->calls;

        if ($this->meanwhile instanceof Closure) {
            ($this->meanwhile)();
        }

        return $this->judgement;
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return true;
    }
}
