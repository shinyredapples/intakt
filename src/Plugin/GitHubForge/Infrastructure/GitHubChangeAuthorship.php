<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Closure;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Intakt\Plugin\GitHubForge\Contract\TrustNotChecked;

// The author GitHub reports for the pull request against this App's own bot account, read with the App's own proof, or against the configured Maintainer App's, so neither a person nor another App passes as one of them.
final readonly class GitHubChangeAuthorship implements ChangeAuthorship
{
    // As GitHub names the account, which no person can take, because a login cannot hold a bracket.
    private const string DEPENDENCY_BOT = 'dependabot[bot]';

    public function __construct(
        private TrustAnswers $github,
        private CheckedInstallationTokens $tokens,
        private SteeringIdentities $identities,
    ) {
    }

    public function isCreatedByIntakt(ChangeId $change): bool
    {
        return $this->isAuthorOf($change, fn (string $login): bool => $this->identities->isBot($login) && $this->identities->isOwn($login));
    }

    public function isCreatedByMaintainer(ChangeId $change): bool
    {
        return $this->isAuthorOf($change, $this->identities->isMaintainer(...));
    }

    public function isCreatedByDependencyBot(ChangeId $change): bool
    {
        return $this->isAuthorOf($change, static fn (string $login): bool => self::DEPENDENCY_BOT === strtolower($login));
    }

    /**
     * @param Closure(string): bool $isTheOne
     *
     * @throws ForgeReadFailed
     */
    private function isAuthorOf(ChangeId $change, Closure $isTheOne): bool
    {
        try {
            return $isTheOne($this->authorOf(PullRequestAddress::of($change)));
        } catch (ChangeNotFound|TrustNotChecked|InstallationNotReadBack|InstallationDoesNotMatchConfiguration|InstallationTokenNotMinted $unanswered) {
            throw new ForgeReadFailed(sprintf('The author of %s could not be checked against this App: %s', $change->value, $unanswered->getMessage()), 0, $unanswered);
        }
    }

    private function authorOf(PullRequestAddress $pull): string
    {
        $user = $this->github->ofInstallation($pull->pullRequestPath(), $this->tokens->current()->value)['user'] ?? null;
        $login = is_array($user) ? ($user['login'] ?? null) : null;

        // An empty login is no author: answering "not Intakt" from it would be recorded for good.
        return is_string($login) && '' !== $login ? $login : throw TrustNotChecked::becauseTheAnswerIsInvalid();
    }
}
