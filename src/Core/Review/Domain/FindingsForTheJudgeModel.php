<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\Verdict;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Sorts the findings the quote check kept into those plain code settles and those the judge's model marks, so the judge step and the progress a waiting caller reads answer "will the judge ask a model" by one rule; a rule, not a service.
#[Exclude]
final readonly class FindingsForTheJudgeModel
{
    public function __construct(private string $change)
    {
    }

    // Returns the findings plain code settles, then the ones the model marks. The verdicts count only when every reviewer of the round gave one, because one that failed without a verdict is never counted as agreeing or as sharing a finding.
    /**
     * @param list<Finding> $kept
     * @param list<Verdict> $verdicts
     *
     * @return array{list<Finding>, list<Finding>}
     */
    public function split(array $kept, array $verdicts, int $reviewers): array
    {
        $every = count($verdicts) === $reviewers ? $verdicts : [];
        $agree = new ReviewersAgree();

        // Plain code ends the step when the reviewers agree, because the model would have nothing to sort (decision D4 of #4031).
        if ([] === $kept || $agree->agree($every, $this->change)) {
            return [$kept, []];
        }

        // A blocking finding every reviewer raised is act without the model, so a P3 or an unshared finding that still needs a mark is all the model is asked about.
        $shared = $agree->sharedBlocking($every, $kept);

        return [$shared, array_values(array_filter($kept, static fn (Finding $finding): bool => !in_array($finding, $shared, true)))];
    }
}
