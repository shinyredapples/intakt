<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class DeployMarkUnusable extends RuntimeException implements ReportableFailure
{
    public static function unreadable(string $markFile, string $reason): self
    {
        return new self(sprintf('The deploy\'s review admission mark %s cannot be read (%s), so no review round starts. Make it a file this user may read, or remove it once no deploy runs.', $markFile, $reason));
    }

    public static function unremovable(string $markFile, string $reason): self
    {
        return new self(sprintf('The deploy\'s review admission mark %s cannot be removed (%s), so review rounds stay held back. Make its folder writable for this user and try again.', $markFile, $reason));
    }

    public static function withoutADrain(string $markFile): self
    {
        return new self(sprintf('No owner drain is in effect, so the deploy wrote no review admission mark at %s and runs nothing. Start the deploy again.', $markFile));
    }
}
