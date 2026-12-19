<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use RuntimeException;
use SensitiveParameter;

// Not yet a failure of the reviewer: the backend expired the job login's access token before the age rule refreshes it, which a refresh mends, so the account is not cooled down and the job's own failure waits here for the run after the refresh.
final class CodexTokenExpired extends RuntimeException
{
    /**
     * @param list<string> $errors
     */
    private function __construct(
        public readonly ReviewJobFailure $failure,
        #[SensitiveParameter]
        public readonly AccountLogin $login,
        // The CLI's messages, redacted of the login, because the account is cooled down by them when the run after the refresh expires too.
        #[SensitiveParameter]
        public readonly array $errors,
    ) {
        parent::__construct('The backend expired the access token of the review job\'s Codex login.', previous: $failure);
    }

    // Null when no message of the CLI is the expiry, so the job's failure stays what it was. A CLI that ended cleanly without an answer waits as a failure, not as an unreadable answer, because an unreadable answer lets the vendor start another job, and an expiry no refresh mended would only meet that job too.
    /**
     * @param list<string> $errors
     */
    public static function among(#[SensitiveParameter] array $errors, ReviewJobFailure|UnreadableJobAnswer $failure, #[SensitiveParameter] AccountLogin $login): ?self
    {
        if (!ReviewJobAnswer::anExpiredCodexTokenAmong($errors)) {
            return null;
        }

        return new self(self::failureOf($failure), $login, $errors);
    }

    // Whatever the CLI's messages say, because its refresh refused by the job's egress means the access token it held was expired, and the message it then writes can read as a lost login that would take the account out (#5272).
    /**
     * @param list<string> $errors
     */
    public static function afterARefusedRefresh(#[SensitiveParameter] array $errors, ReviewJobFailure|UnreadableJobAnswer $failure, #[SensitiveParameter] AccountLogin $login): self
    {
        return new self(self::failureOf($failure), $login, $errors);
    }

    private static function failureOf(ReviewJobFailure|UnreadableJobAnswer $failure): ReviewJobFailure
    {
        return $failure instanceof UnreadableJobAnswer ? ReviewJobFailure::tokenExpired(Provider::Codex, $failure->usage) : $failure;
    }
}
