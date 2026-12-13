<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Override;

// One title and description for every pull request, because the tests that build a watched project by hand judge something other than which pull request they read.
final readonly class RecordedTitle implements ChangeTexts
{
    public function __construct(
        private string $title = 'feat: add the thing',
        private string $description = '',
    ) {
    }

    #[Override]
    public function publishedOf(string $project, ChangeId $change): ChangeText
    {
        return new ChangeText($this->title, $this->description);
    }
}
