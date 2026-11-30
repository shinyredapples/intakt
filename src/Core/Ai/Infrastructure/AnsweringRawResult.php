<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewServerReads;
use Override;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The raw answer of the account that answered, never of one that was limited before it, because the approval check takes a review server read from it and the usage is extracted from it; excluded from the container because AccountFailoverPlatform builds one per call.
#[Exclude]
final readonly class AnsweringRawResult implements RawResultInterface, ReviewServerReads
{
    public function __construct(private TypedRejectionConverter $converter)
    {
    }

    #[Override]
    public function getData(): array
    {
        return $this->answering()->getData();
    }

    #[Override]
    public function getDataStream(): iterable
    {
        return $this->answering()->getDataStream();
    }

    #[Override]
    public function getObject(): object
    {
        return $this->answering()->getObject();
    }

    #[Override]
    public function readThrough(ReviewServerAccess $access): bool
    {
        $answering = $this->answering();

        return $answering instanceof ReviewServerReads && $answering->readThrough($access);
    }

    private function answering(): RawResultInterface
    {
        return $this->converter->answering()->getRawResult();
    }
}
