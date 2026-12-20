<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ledger\Contract\AppendResult;
use RuntimeException;

final class ReviewEventNotRecorded extends RuntimeException
{
    private function __construct(string $message, private readonly AppendResult $result)
    {
        parent::__construct($message);
    }

    public static function for(string $kind, AppendResult $result): self
    {
        return new self(sprintf('The ledger did not store the %s event: %s', $kind, (string) $result->failure), $result);
    }

    public function wasLockedOut(): bool
    {
        return $this->result->wasLockedOut();
    }
}
