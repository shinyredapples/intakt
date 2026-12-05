<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

final readonly class ResolvedModel
{
    /**
     * @param non-empty-string  $model
     * @param positive-int|null $maxOutput
     */
    public function __construct(
        public Provider $provider,
        public string $model,
        public ?int $maxOutput = null,
    ) {
    }

    /**
     * @param positive-int $maxOutput
     */
    public function withMaxOutput(int $maxOutput): self
    {
        return clone ($this, ['maxOutput' => $maxOutput]);
    }

    // The model before the pinned router provider, so a pinned fallback is told apart from a substitute, another model there. Only PinnedProvider's `owner/model:provider` form pins, so `llama3:8b` and `llama3:70b`, or two `ft:` models, stay two. `?options` never decide identity.
    public function isTheSameModelAs(self $other): bool
    {
        return $this->provider === $other->provider && $this->modelPart() === $other->modelPart();
    }

    // Only a fallback that names another router provider, because an unpinned alias or a routing policy (`:fastest`) may go to the provider whose pin cools; read without `?options`, so the own pin with other options is no fallback of itself.
    public function isPinnedFallbackOf(self $own): bool
    {
        $pinned = PinnedProvider::pinnedBy($this->model);

        return null !== $pinned && $pinned !== PinnedProvider::pinnedBy($own->model) && $this->isTheSameModelAs($own);
    }

    private function modelPart(): string
    {
        $tail = PinnedProvider::tailOf($this->model);
        $name = explode('?', $this->model, 2)[0];

        return null === $tail ? $name : substr($name, 0, -strlen($tail) - 1);
    }
}
