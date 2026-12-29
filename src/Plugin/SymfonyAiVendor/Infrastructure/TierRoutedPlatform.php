<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\ReviewFileReads;
use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Contract\TierPart;
use Intakt\Core\Ai\Contract\TierRequest;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\CheckoutReads;
use Intakt\Core\Review\Contract\ReviewTool;
use Override;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Lets an agent call the one model chosen for its review: every round goes to it whatever model the agent names, so no other provider continues the conversation, and every round is kept so the vendor can settle the usage of all of them; excluded from the container because one is built per review (SymfonyAiVendor creates it with new), so its rounds never outlive the review.
#[Exclude]
final class TierRoutedPlatform implements PlatformInterface, CheckoutReads
{
    /**
     * @var list<DeferredResult>
     */
    private array $rounds = [];

    private bool $asked = false;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        private readonly TierInvoker $tiers,
        public readonly ResolvedModel $answering,
        public readonly array $options = [],
        private readonly ?ModelCatalogInterface $catalog = null,
    ) {
    }

    /**
     * @return list<DeferredResult>
     */
    public function rounds(): array
    {
        return $this->rounds;
    }

    // Not read from the rounds, because a call that throws adds none although its request may have been sent and paid for.
    public function wasAsked(): bool
    {
        return $this->asked;
    }

    // Only through this call's own server and from its own rounds, because a read elsewhere showed the reviewer nothing of this checkout; no paths prove nothing.
    #[Override]
    public function readEveryFileOf(Paths $paths): bool
    {
        $access = $this->options[ReviewServerAccess::OPTION] ?? null;

        if ($paths->isEmpty() || !$access instanceof ReviewServerAccess) {
            return false;
        }

        return [] === array_diff([...$paths], $this->filesReadThrough($access));
    }

    #[Override]
    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $request = is_array($input) ? $this->partsOf($input) : TierRequest::of($input);
        $this->asked = true;
        $round = $this->tiers->invoke($this->answering, $request->withDefaults(...$options)->withDefaults(...$this->options));
        $this->rounds[] = $round;

        return $round;
    }

    #[Override]
    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->catalog ?? ($this->answering->provider->streams() ? new FallbackModelCatalog() : new UnstreamedModelCatalog());
    }

    /**
     * @return list<string>
     */
    private function filesReadThrough(ReviewServerAccess $access): array
    {
        $read = [];
        foreach ($this->rounds as $round) {
            $raw = $round->getRawResult();
            if ($raw instanceof ReviewFileReads) {
                $read = [...$read, ...$raw->filesReadThrough($access, ReviewTool::ReadFile->value)];
            }
        }

        return $read;
    }

    /**
     * @param array<mixed> $input
     */
    private function partsOf(array $input): TierRequest
    {
        $parts = [];
        foreach ($input as $key => $value) {
            $parts[] = new TierPart($key, $value);
        }

        return TierRequest::ofParts(...$parts);
    }
}
