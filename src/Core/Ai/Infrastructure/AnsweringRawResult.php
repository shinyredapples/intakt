<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewServerReads;
use Override;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Needed because DeferredResult fixes its raw result when it is built, before a limit can hand the call to the next account: every reader asks the account whose answer is read, so the review-server read proof and the usage read from the raw answer never come from the account that was left; excluded from the container because AccountFailoverPlatform builds one per call.
#[Exclude]
final readonly class AnsweringRawResult implements RawResultInterface, ReviewServerReads
{
    public function __construct(private TypedRejectionConverter $converter)
    {
    }

    #[Override]
    public function getData(): array
    {
        return $this->ofTheAnswer()->getData();
    }

    #[Override]
    public function getDataStream(): iterable
    {
        return $this->ofTheAnswer()->getDataStream();
    }

    #[Override]
    public function getObject(): object
    {
        return $this->ofTheAnswer()->getObject();
    }

    // False for a raw answer that reports no reads, so an approval never counts on a read no account showed.
    #[Override]
    public function readThrough(ReviewServerAccess $access): bool
    {
        $raw = $this->ofTheAnswer();

        return $raw instanceof ReviewServerReads && $raw->readThrough($access);
    }

    private function ofTheAnswer(): RawResultInterface
    {
        return $this->converter->answer()->getRawResult();
    }
}
