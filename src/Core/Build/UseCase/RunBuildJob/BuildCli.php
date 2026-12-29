<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Job\Contract\EgressLogin;
use Intakt\Core\Job\Contract\JobRefused;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Everything that differs by vendor in one place, so the login, the one host the job may reach and the script's arguments cannot disagree (docs/design/05-architecture/14-threat-model.md, "The login of a build").
#[Exclude]
final readonly class BuildCli
{
    private function __construct(
        public string $model,
        public string $host,
        public ?EgressLogin $login,
        private Provider $provider,
    ) {
    }

    /**
     * @param array<string, string> $hosts
     *
     * @throws BuildLoginNotProtected
     */
    public static function signedIn(ResolvedModel $model, ?AccountLogin $login, array $hosts): self
    {
        // Never another provider's login, because the gateway would send it to this provider's host.
        if ($login instanceof AccountLogin && $login->account->provider !== $model->provider) {
            throw BuildLoginNotProtected::for($model->provider);
        }

        $host = $hosts[$model->provider->value];

        return Provider::Codex === $model->provider ? self::codex($model->model, $host, $login) : self::claudeCode($model->model, $host, $login);
    }

    // The gateway and its pass on the command line, which every command of the job may read, because they are worth nothing outside this one job.
    /**
     * @return list<string>
     */
    public function arguments(): array
    {
        $gateway = $this->login instanceof EgressLogin ? [EgressLogin::GATEWAY, $this->login->pass] : [];

        // Named for Codex alone, because the script runs Claude Code when no CLI is named.
        return Provider::Codex === $this->provider ? [...$gateway, $this->provider->value] : $gateway;
    }

    // Only with a sign-in, because a login of the image's own would be a file every command of the session could read.
    private static function codex(string $model, string $host, ?AccountLogin $login): self
    {
        $signIn = $login->codex ?? throw BuildLoginNotProtected::for(Provider::Codex);

        // Translated, because to the build an unusable Codex login is one the proxy cannot protect, whichever of its fields is malformed.
        try {
            $sent = new EgressLogin($host, $signIn->accessToken(), $signIn->accountId);
        } catch (JobRefused) {
            throw BuildLoginNotProtected::for(Provider::Codex);
        }

        // Refused, because the returned work is searched for the token as the login file holds it, and the gateway would send another form of it.
        if ($sent->token() !== $signIn->accessToken()) {
            throw BuildLoginNotProtected::for(Provider::Codex);
        }

        return new self($model, $host, $sent, Provider::Codex);
    }

    // Without a login too, because a build run by hand then signs in with whatever the image itself holds.
    private static function claudeCode(string $model, string $host, ?AccountLogin $login): self
    {
        return new self($model, $host, $login instanceof AccountLogin ? new EgressLogin($host, $login->token()) : null, Provider::ClaudeCode);
    }
}
