<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Plugin\Forge\Contract\CommitId;

// The key beside the verdict, because a posted request whose verdict is not found was still laid out as a verdict's, and its missing parts must go on where its first one stopped. Neither for the request at the end.
final readonly class HeadRequest
{
    public function __construct(
        public CommitId $head,
        public ?string $raisedBy = null,
        public ?AskAboutVerdict $verdict = null,
    ) {
    }

    public function withoutReason(): self
    {
        return clone($this, ['verdict' => $this->verdict?->withoutReason()]);
    }
}
