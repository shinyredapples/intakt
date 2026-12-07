<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

// A fixed text, because the demo shows it to a visitor and a provider's own error text can carry anything.
final readonly class DemoProviderBusy
{
    public const string REASON = 'The provider limited the demo reviewer\'s calls. Try the demo again in a few minutes.';
}
