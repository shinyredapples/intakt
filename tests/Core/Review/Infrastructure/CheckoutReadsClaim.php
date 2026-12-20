<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\CheckoutReads;
use Override;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;

// Needed because Symfony AI's mock platform shows no CLI events, while the vendor's platform answers which files its CLI read through the round's checkout.
final readonly class CheckoutReadsClaim implements PlatformInterface, CheckoutReads
{
    public function __construct(private PlatformInterface $inner, private Paths $read)
    {
    }

    #[Override]
    public function readEveryFileOf(Paths $paths): bool
    {
        return [] === array_diff([...$paths], [...$this->read]);
    }

    #[Override]
    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        return $this->inner->invoke($model, $input, $options);
    }

    #[Override]
    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->inner->getModelCatalog();
    }
}
