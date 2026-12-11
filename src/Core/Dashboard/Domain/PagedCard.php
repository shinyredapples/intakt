<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// A card with the scopes whose page holds it, so the project filter can show the right page of a column without a request.
final readonly class PagedCard
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(public Review $review, public array $scopes)
    {
    }
}
