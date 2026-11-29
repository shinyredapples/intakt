<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Override;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\Test\MockModelCatalog;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Throwable;

// An account whose raw answer says whether the CLI read through the review server, as a subscription CLI's events do, and that can fail when the answer is read; Symfony AI's mock platform answers with no such events.
final readonly class ClaimingAReviewServerRead implements PlatformInterface, ResultConverterInterface
{
    public function __construct(private bool $read, private ?Throwable $failure = null)
    {
    }

    #[Override]
    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        return new DeferredResult($this, new ReviewServerReadClaim($this->read));
    }

    #[Override]
    public function getModelCatalog(): ModelCatalogInterface
    {
        return new MockModelCatalog();
    }

    #[Override]
    public function supports(Model $model): bool
    {
        return true;
    }

    #[Override]
    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return new TextResult('approve');
    }

    #[Override]
    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        return null;
    }
}
