<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;

// Answers the judge by a finding's text, because the round gives the findings their ids only after the reviewers answered; a finding it does not name gets no judge answer at all.
final readonly class VerdictStepMarkingByText implements Vendor
{
    /**
     * @param array<string, array{Mark, string}> $marks
     */
    public function __construct(
        private Vendor $reviewers,
        private array $marks,
    ) {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        return $this->reviewers->review($project, $tier, $request);
    }

    #[Override]
    public function verdictStep(string $project, VerdictStepRequest $request): VerdictStepCall
    {
        $named = array_filter($request->findings, fn (Finding $finding): bool => array_key_exists($finding->text, $this->marks));

        return new VerdictStepCall(array_values(array_map($this->marked(...), $named)));
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return $this->reviewers->mapsAModelTo($project, $tier);
    }

    private function marked(Finding $finding): DecidedFinding
    {
        [$mark, $note] = $this->marks[$finding->text];

        return new DecidedFinding($finding->id, $mark, null, $note);
    }
}
