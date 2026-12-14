<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\ReviewRequest;

// One rule for where a review runs, because the vendor routes by it and ApprovalWithoutRead asks a retry for the proof that route can give.
final class JobRoute
{
    // The one switch for where a subscription CLI reviews, when the install has a container engine; Codex is here only together with the citation rule of JobVerdict::counted(), because its job reads no file its events show. An API-key provider has no CLI in the review image.
    private const array PROVIDERS = [Provider::ClaudeCode, Provider::Codex];

    public static function takes(ResolvedModel $answering, ReviewRequest $request): bool
    {
        return $request->job instanceof JobReview && self::takesProvider($answering->provider);
    }

    public static function takesProvider(Provider $provider): bool
    {
        return in_array($provider, self::PROVIDERS, true);
    }
}
