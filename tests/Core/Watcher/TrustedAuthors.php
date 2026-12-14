<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher;

use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use NoDiscard;
use Override;

// One answer for every author, because the tests that build a watched project by hand judge something other than who wrote the title.
final readonly class TrustedAuthors implements AuthorTrust
{
    public function __construct(
        private bool $trusted = true,
    ) {
    }

    #[Override]
    #[NoDiscard('an author nobody looks at may run code on the host')]
    public function isAuthorTrusted(ChangeId $change, CommitId $head): bool
    {
        return $this->trusted;
    }
}
