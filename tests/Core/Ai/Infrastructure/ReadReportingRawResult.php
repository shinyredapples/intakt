<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewServerReads;
use Override;
use Symfony\AI\Platform\Result\RawResultInterface;

// A raw answer that says whether its account read through the review server, as a subscription CLI's does, because Symfony AI's mock platform hands over one that reports no reads.
final readonly class ReadReportingRawResult implements RawResultInterface, ReviewServerReads
{
    public function __construct(
        private RawResultInterface $answer,
        private string $account,
        private bool $read,
    ) {
    }

    #[Override]
    public function getData(): array
    {
        return ['account' => $this->account];
    }

    #[Override]
    public function getDataStream(): iterable
    {
        return [['account' => $this->account]];
    }

    #[Override]
    public function getObject(): object
    {
        return $this->answer->getObject();
    }

    #[Override]
    public function readThrough(ReviewServerAccess $access): bool
    {
        return $this->read;
    }
}
