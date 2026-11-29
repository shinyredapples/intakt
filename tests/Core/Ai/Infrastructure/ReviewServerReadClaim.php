<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewServerReads;
use Override;
use Symfony\AI\Platform\Result\RawResultInterface;

// A raw answer that only says whether the CLI read through the review server, as its events do.
final readonly class ReviewServerReadClaim implements RawResultInterface, ReviewServerReads
{
    public function __construct(private bool $read)
    {
    }

    #[Override]
    public function getData(): array
    {
        return [];
    }

    #[Override]
    public function getDataStream(): iterable
    {
        return [];
    }

    #[Override]
    public function getObject(): object
    {
        return $this;
    }

    #[Override]
    public function readThrough(ReviewServerAccess $access): bool
    {
        return $this->read;
    }
}
