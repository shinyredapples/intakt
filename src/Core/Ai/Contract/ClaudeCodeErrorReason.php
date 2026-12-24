<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

// One rule for a call in Intakt's own process and for a review job, because the CLI gives a failed result the subtype "success" and tells why it failed only in the result's text; the caller redacts that text, which can echo a login.
final readonly class ClaudeCodeErrorReason
{
    // Both fields as the CLI's result event holds them, of any type, because its output is untrusted: only a true flag marks an error, and a text without a word gives no reason.
    public static function in(mixed $isError, mixed $result): ?string
    {
        return true === $isError && is_string($result) && '' !== trim($result) ? $result : null;
    }
}
