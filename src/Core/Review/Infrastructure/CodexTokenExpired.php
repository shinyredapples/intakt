<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use RuntimeException;
use SensitiveParameter;

// Not yet a failure of the reviewer: the backend expired the job login's access token before the age rule refreshes it, which a refresh mends, so the account is not cooled down and the job's own failure waits here for the run after the refresh.
final class CodexTokenExpired extends RuntimeException
{
    public readonly ReviewJobFailure $failure;

    // A CLI that ended cleanly without an answer waits as a failure, not as an unreadable answer, because an unreadable answer lets the vendor start another job, and an expiry no refresh mended would only meet that job too.
    /**
     * @param list<string> $errors
     */
    public function __construct(
        ReviewJobFailure|UnreadableJobAnswer $failure,
        #[SensitiveParameter]
        public readonly AccountLogin $login,
        // The CLI's messages, redacted of the login, and the start of the job that wrote them, because the account is cooled down by them when the run after the refresh expires too.
        #[SensitiveParameter]
        public readonly array $errors,
        public readonly DateTimeImmutable $jobStartedAt,
    ) {
        $this->failure = $failure instanceof UnreadableJobAnswer ? ReviewJobFailure::tokenExpired(Provider::Codex, $failure->usage) : $failure;
        parent::__construct('The backend expired the access token of the review job\'s Codex login.', previous: $this->failure);
    }
}
