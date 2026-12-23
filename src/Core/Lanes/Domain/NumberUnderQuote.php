<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// How a number that does not start at 1 is taken right under a quoted paragraph, because Markdown readers differ there and both readings count.
enum NumberUnderQuote: string
{
    case GoesOnWithTheQuote = 'goes_on_with_the_quote';
    case OpensAnItem = 'opens_an_item';
}
