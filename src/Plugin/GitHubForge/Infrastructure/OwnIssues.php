<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\TrustNotChecked;

// Whose issue it is, told by its author, because GitHub names the App on the comments an App writes but answers `performed_via_github_app: null` for its issues (#5813).
final readonly class OwnIssues
{
    public function __construct(
        private SteeringIdentities $identities,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     */
    public function author(): string
    {
        try {
            return $this->identities->ownLogin();
        } catch (TrustNotChecked $unchecked) {
            throw new ForgeReadFailed($unchecked->getMessage(), $unchecked->getCode(), previous: $unchecked);
        }
    }

    // Without regard to case, because GitHub logins ignore it.
    /**
     * @param array<mixed> $issue
     */
    public static function isBy(string $author, array $issue): bool
    {
        $user = $issue['user'] ?? null;
        $login = is_array($user) ? ($user['login'] ?? null) : null;

        return is_string($login) && strtolower($login) === strtolower($author);
    }
}
