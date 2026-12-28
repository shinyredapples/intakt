<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Job\Contract\EgressLogin;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The vendor's CLI of one build job: the model it runs, the one host it may reach and the sign-in its proxy holds (docs/design/05-architecture/14-threat-model.md, "The login of a build").
#[Exclude]
final readonly class BuildCli
{
    private const string CLAUDE_CODE_HOST = 'api.anthropic.com';

    private const string CODEX_HOST = 'chatgpt.com';

    private function __construct(
        public string $model,
        public string $host,
        public ?EgressLogin $login,
        private Provider $provider,
    ) {
    }

    /**
     * @throws BuildLoginNotProtected
     */
    public static function signedIn(ResolvedModel $model, ?AccountLogin $login): self
    {
        // Never another provider's login, because the gateway would send it to this provider's host.
        if ($login instanceof AccountLogin && $login->account->provider !== $model->provider) {
            throw BuildLoginNotProtected::for($model->provider);
        }

        return Provider::Codex === $model->provider ? self::codex($model->model, $login) : self::claudeCode($model->model, $login);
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

    // Without a login too, because a build run by hand then signs in with whatever the image itself holds.
    private static function claudeCode(string $model, ?AccountLogin $login): self
    {
        return new self($model, self::CLAUDE_CODE_HOST, $login instanceof AccountLogin ? new EgressLogin(self::CLAUDE_CODE_HOST, $login->token()) : null, Provider::ClaudeCode);
    }

    // Only with a sign-in, because a login of the image's own would be a file every command of the session could read.
    private static function codex(string $model, ?AccountLogin $login): self
    {
        $signIn = $login?->codex ?? throw BuildLoginNotProtected::for(Provider::Codex);

        return new self($model, self::CODEX_HOST, new EgressLogin(self::CODEX_HOST, $signIn->accessToken(), $signIn->accountId), Provider::Codex);
    }
}
