<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Substitution;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\SubstituteRequired;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;

// The own model of the named roles is out, refused as the shipped vendor refuses it before any call, because a test of the round's turns needs no provider stack.
final class OwnModelOutForRole implements Vendor
{
    /** @var list<string> */
    public array $substituted = [];

    /**
     * @param list<string>          $out
     * @param Closure(): void|null $beforeTheRefusal
     */
    public function __construct(private readonly Vendor $vendor, public array $out, private readonly ?Closure $beforeTheRefusal = null)
    {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        $role = $request->conversation->rolePrompt;

        if (!in_array($role, $this->out, true)) {
            return $this->vendor->review($project, $tier, $request);
        }

        if (Substitution::NotYet === $request->substitution && $this->beforeTheRefusal instanceof Closure) {
            ($this->beforeTheRefusal)();
        }

        SubstituteRequired::unlessAllowed($request, new ResolvedModel(Provider::OpenAi, RoundFixture::SUBSTITUTE_MODEL));
        $this->substituted[] = $role;

        return new VendorReview($this->vendor->review($project, $tier, $request)->verdict, Provider::OpenAi, RoundFixture::SUBSTITUTE_MODEL);
    }

    #[Override]
    public function verdictStep(string $project, VerdictStepRequest $request): VerdictStepCall
    {
        return $this->vendor->verdictStep($project, $request);
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return $this->vendor->mapsAModelTo($project, $tier);
    }
}
