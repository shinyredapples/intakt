<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\AccountLogin;
use RuntimeException;
use SensitiveParameter;

// Not yet a failure of the reviewer: the backend expired the job login's access token before the age rule refreshes it, which a refresh mends, so the account is not cooled down and the job's own failure waits here for the run after the refresh.
final class CodexTokenExpired extends RuntimeException
{
    /**
     * @param list<string> $errors the CLI's error messages, redacted of the login, for the cooldown when the run after the refresh expires too
     */
    public function __construct(
        public readonly ReviewJobFailure|UnreadableJobAnswer $failure,
        #[SensitiveParameter]
        public readonly AccountLogin $login,
        #[SensitiveParameter]
        public readonly array $errors,
    ) {
        parent::__construct('The backend expired the access token of the review job\'s Codex login.', previous: $failure);
    }
}
