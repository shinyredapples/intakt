<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// Shared by every read that bounds a job's log by its steps' moments, so a log line and a step are measured alike.
final readonly class LogStamps
{
    // Without the Unicode modifier, because the rest of a log line is the change's own output and need not be valid UTF-8.
    private const string MOMENT = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/';
    // GitHub writes whole-second step moments with this fraction, so it says no more than a moment without one.
    private const string WHOLE_SECOND_FRACTION = '000';
    private const string ZERO_OFFSET = '/^[+-]00:00\z/';

    public function __construct(private GitHubMoments $moments)
    {
    }

    public function isMoment(string $text): bool
    {
        return 1 === preg_match(self::MOMENT, $text);
    }

    /**
     * @throws ForgeReadFailed
     */
    public function momentOf(string $text): LogMoment
    {
        if (1 !== preg_match(self::MOMENT, $text, $parts)) {
            throw new ForgeReadFailed('GitHub answered a moment this forge cannot read.');
        }

        $fraction = $parts[2];
        // Written as `Z` before parsing, because the parser reads only a moment that formats back to its text and formats a zero offset as `Z`.
        $offset = (string) preg_replace(self::ZERO_OFFSET, 'Z', $parts[3]);

        return new LogMoment(
            $this->moments->parse($parts[1].$offset)->getTimestamp(),
            (int) str_pad($fraction, 9, '0'),
            '' === $fraction || self::WHOLE_SECOND_FRACTION === $fraction,
        );
    }
}
