<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use NoDiscard;

// The forge's own secret scan for a module that files issue text itself, because redaction alone can miss a credential of a known shape. A scan that cannot run fails, so nothing unscanned is filed.
interface OutgoingTextScan
{
    /**
     * @throws ForgeWriteFailed
     */
    #[NoDiscard]
    public function findsSecretIn(string $text): bool;
}
