<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Untrusted, because the builder wrote the text, so a reader escapes and redacts it before a person sees it.
final readonly class ParkedChoice
{
    public function __construct(
        public string $text,
    ) {
    }
}
