<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class DrainInputRefused extends RuntimeException implements ReportableFailure
{
    public static function withoutAnEnd(): self
    {
        return new self('Nothing was drained: give the end of the drain, such as "+2 hours", or run a deploy with --wait -- <command>.');
    }

    public static function withWordsAfterTheEnd(): self
    {
        return new self('Nothing was drained: a drain takes only its end, and one with a space needs quotes, such as "+2 hours". To run a command on the drained install, use --wait -- <command>.');
    }

    public static function withoutTheSeparator(): self
    {
        return new self('Nothing was drained: --wait runs only the command after "--", as in intakt:drain --wait -- <command>.');
    }

    public static function withoutACommand(): self
    {
        return new self('Nothing was drained: no command follows "--"; write intakt:drain --wait -- <command>.');
    }

    public static function withWordsBeforeTheSeparator(): self
    {
        return new self('Nothing was drained: --wait takes no end, because the deploy lifts its own drain; write the command after "--", as in intakt:drain --wait -- <command>.');
    }
}
