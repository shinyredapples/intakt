<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Contract;

use InvalidArgumentException;

final readonly class LiveEvent
{
    public function __construct(
        public string $topic,
        public string $turboStream,
        public ?string $id = null,
    ) {
        // Refused here, because an update without a topic would be accepted by no hub and reach no page.
        if ('' === trim($topic)) {
            throw new InvalidArgumentException('A live event needs a topic.');
        }

        // Refused, because no page could ask the hub for what came after a blank id.
        if (null !== $id && '' === trim($id)) {
            throw new InvalidArgumentException('A live event id may not be blank.');
        }
    }
}
