<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Intakt\Plugin\Forge\Contract\IssueNumbers;

// GitHub's closing keywords told once, because work intake and the forge's pull request history must not disagree about the task a pull request belongs to.
final readonly class ClosingReferences
{
    private const string CLOSING = '/\b(?:close[sd]?|fix(?:e[sd])?|resolve[sd]?)\s*:?\s+#(\d+)\b/i';

    public function in(string $body): IssueNumbers
    {
        preg_match_all(self::CLOSING, $body, $keywords);

        return new IssueNumbers(...array_map(intval(...), $keywords[1]));
    }
}
