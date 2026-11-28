<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

// The smallest object a streamed answer can be read into, because the hand-off tests need one that names no part of a review.
final readonly class StreamedNote
{
    public function __construct(public string $text = '')
    {
    }
}
