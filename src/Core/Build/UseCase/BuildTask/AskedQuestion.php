<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;

// The question a build ends with and the job that asked it, if any, because the parked or refused row of the build job names the job's stop cause and usage beside it.
final readonly class AskedQuestion
{
    // Fixed words, because the failure is printed and stored and must repeat nothing of the question.
    public const string HOLDS_LOGIN = 'the question holds the value of a credential mounted into the build job';

    public function __construct(
        public BuildQuestion $question,
        public ?BuildJobOutcome $job = null,
    ) {
    }

    // Before the parking, because a parked question is stored and shown; refused, not redacted, because the builder can ask again without the value.
    public static function checkedForTheLogin(BuildQuestion $question, BuildJobOutcome $job): BuildJobOutcome|EndedStep
    {
        foreach ($job->login instanceof AccountLogin ? $job->login->secrets() : [] as $secret) {
            if ($question->holds($secret)) {
                return EndedStep::ofBuildJob(self::HOLDS_LOGIN, $job);
            }
        }

        return $job;
    }

    public static function in(BuildJobOutcome|BuildQuestion|EndedStep|AcceptedHandBack|PrePushResult|PushedBranch|string|null $result): ?self
    {
        if ($result instanceof BuildQuestion) {
            return new self($result);
        }

        return $result instanceof BuildJobOutcome && $result->question instanceof BuildQuestion ? new self($result->question, $result) : null;
    }
}
