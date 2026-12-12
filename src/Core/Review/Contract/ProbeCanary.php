<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Intakt's own fixed probe, which must print its known line through the probe path; one home for the watcher's canary after a boot and the probes line of the review output, so both judge the path the same way.
final readonly class ProbeCanary
{
    public const string KNOWN_LINE = 'intakt probe canary: the instance answered';

    public const string NAME = 'IntaktProbeCanary.php';

    // Asks the instance bin/probe booted, so one line proves the boot, the probe's own namespace and its loopback; errors are ignored, because the app answers / on the instance's port with 400.
    public const string SCRIPT = <<<'PHP'
        <?php

        $answer = @file_get_contents(getenv('INTAKT_INSTANCE_URL').'/', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));

        if (false === $answer) {
            fwrite(STDERR, "the instance did not answer\n");
            exit(1);
        }

        echo "intakt probe canary: the instance answered\n";

        PHP;

    public static function file(): ProbeFile
    {
        return new ProbeFile(self::NAME, self::SCRIPT);
    }

    // Null when the canary passed, with its line ended by LF or CRLF; otherwise the reason, unredacted, because the reason carries a tool's output and each caller redacts it where it stores or shows it.
    public static function failureOf(ProbeOutcome $outcome): ?string
    {
        return match (true) {
            ProbeState::Ran !== $outcome->state => $outcome->output,
            0 === $outcome->exitCode && in_array(self::KNOWN_LINE, explode("\n", str_replace("\r\n", "\n", $outcome->output)), true) => null,
            default => sprintf('the canary probe ended with exit code %d without its line: %s', $outcome->exitCode, trim($outcome->output)),
        };
    }
}
