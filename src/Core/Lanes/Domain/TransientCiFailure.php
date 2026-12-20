<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\RedactedCiExcerpt;

// Plain patterns over the redacted excerpt and nothing else, because only a failure that shows no result from the project's code may run again, and anything the list does not name goes back as red CI: docs/design/05-architecture/08-merge.md.
enum TransientCiFailure: string
{
    case NameResolution = 'name_resolution';
    case ConnectionLost = 'connection_lost';
    case RegistryServerError = 'registry_server_error';
    case RunnerLost = 'runner_lost';

    // A registry or the forge as the host on the same line, never after a path's slash, because a network error reaching anything else may be the project's own code at work.
    private const string REGISTRY = '/(?:^|[\s\'"(@=]|:\/\/)(?:[a-z0-9-]+\.)*(?:github\.com|githubusercontent\.com|ghcr\.io|packagist\.org|getcomposer\.org|npmjs\.org|yarnpkg\.com|pypi\.org|pythonhosted\.org|docker\.io|rubygems\.org|crates\.io)(?![a-z0-9.-])/i';

    // Any of these anywhere in the excerpt, also behind a timestamp or an annotation like ##[error], makes it a finding of the project, because a test or gate may print network errors of its own.
    private const string FINDING = '/(?:^|[\s\]])(?:FAILURES!|ERRORS!|Tests: \d+, Assertions|There (?:was|were) \d+ (?:failure|error)s?:|\d+\) [\w\\\\]+::\w+|\[ERROR\] Found \d+ error|not ok \d+|FAIL\b|Failed asserting\b|AssertionError\b|Assertion failed\b)/im';

    public static function of(FailedJobsResult $failed): ?self
    {
        // One failed job of one run only, because the excerpt shows the first failed job alone, and a sibling it does not show could be a finding.
        if (1 !== $failed->count || 1 !== count($failed->runs) || !$failed->excerpt instanceof RedactedCiExcerpt) {
            return null;
        }

        $text = $failed->excerpt->text;
        if (1 === preg_match(self::FINDING, $text)) {
            return null;
        }

        return array_find(self::cases(), static fn (self $signature): bool => array_any(explode("\n", $text), $signature->matches(...)));
    }

    private function matches(string $line): bool
    {
        return 1 === preg_match($this->pattern(), $line) && (self::RunnerLost === $this || 1 === preg_match(self::REGISTRY, $line));
    }

    private function pattern(): string
    {
        return match ($this) {
            self::NameResolution => '/could not resolve host|getaddrinfo (?:ENOTFOUND|EAI_AGAIN)|temporary failure in name resolution|name or service not known/i',
            // A refused connection is neither, because nothing listened, so it is no network outage on the way.
            self::ConnectionLost => '/connection timed out|operation timed out|connection reset by peer|ETIMEDOUT|ECONNRESET|failed to connect to .*\btimed out\b/i',
            // Only with an HTTP status before the number, so a size or a count that starts with 5 is no server error.
            self::RegistryServerError => '/\b(?:HTTP(?:\/[\d.]+)?(?: error)?|status(?: code)?:?|returned (?:error|(?:HTTP )?status(?: code)?):?)\s+5\d\d\b(?!\s*(?:bytes?|[kmg]i?b|ms|s|seconds?)\b)|\b5\d\d\s+(?:internal server error|bad gateway|service unavailable|gateway time-?out)\b/i',
            self::RunnerLost => '/the runner has received a shutdown signal|runner\b.*\blost communication with the server/i',
        };
    }
}
