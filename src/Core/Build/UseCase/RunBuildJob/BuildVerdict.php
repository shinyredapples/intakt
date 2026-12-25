<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

enum BuildVerdict: string
{
    case Built = 'built';
    case NoCommits = 'no_commits';
    case NoPullRequestText = 'no_pull_request_text';
    case MemoryKilled = 'memory_killed';
    case Asked = 'asked';
    case QuestionRefused = 'question_refused';
    case RemainderRefused = 'remainder_refused';
    case RemainderNotCollected = 'remainder_not_collected';
    case NoGatewayPass = 'no_gateway_pass';
    case TimedOut = 'timed_out';
    case NoResult = 'no_result';

    public function reason(): string
    {
        return match ($this) {
            self::Built => 'the build handed back a bundle and the pull request text',
            self::NoCommits => 'the build made no commit on the task\'s branch',
            self::NoPullRequestText => 'the build wrote no pull request text to PR.md',
            self::Asked => 'the build ended with a question instead of a change',
            self::QuestionRefused => 'the build ended with a question that breaks the question rule',
            self::RemainderRefused => 'the build handed back a remainder that breaks the remainder rule',
            self::RemainderNotCollected => 'the build job could not collect the work the build left out for size',
            self::NoGatewayPass => 'the build job had no pass for its login gateway',
            self::MemoryKilled => 'the build job ran out of memory',
            self::TimedOut => 'the build job ran out of time',
            self::NoResult => 'the build job left an output the runner refuses to read or could not clear its output',
        };
    }
}
