<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\ReviewFileReads;
use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewServerReads;
use Intakt\Core\Git\Contract\Paths;
use Override;
use Symfony\AI\Platform\Result\RawResultInterface;

// Holds no data, because the approval checks read only what the CLI's events show read through the review server: a claimed read is one of the file READ.
final readonly class ReviewServerReadClaim implements RawResultInterface, ReviewServerReads, ReviewFileReads
{
    public const string READ = 'src/a.php';

    public function __construct(private bool $read)
    {
    }

    #[Override]
    public function getData(): array
    {
        return [];
    }

    #[Override]
    public function getDataStream(): iterable
    {
        return [];
    }

    #[Override]
    public function getObject(): object
    {
        return $this;
    }

    #[Override]
    public function readThrough(ReviewServerAccess $access): bool
    {
        return $this->read;
    }

    #[Override]
    public function filesReadThrough(ReviewServerAccess $access, string $tool): Paths
    {
        return $this->read ? new Paths(self::READ) : new Paths();
    }
}
