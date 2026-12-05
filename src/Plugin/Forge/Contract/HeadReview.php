<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Outside text, because anyone who may comment on a pull request writes it.
final readonly class HeadReview
{
    public function __construct(
        public string $author,
        public string $body,
    ) {
    }
}
