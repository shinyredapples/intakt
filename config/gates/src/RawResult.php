<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because a consumer reads this file for which gates and tests failed and for nothing else, no finding text goes into it, and the full report is never its source.
final readonly class RawResult
{
    public const string VARIABLE = 'INTAKT_CHECK_RESULT';

    private function __construct(private string $file)
    {
    }

    public static function asked(): ?self
    {
        $file = getenv(self::VARIABLE);

        return is_string($file) && '' !== $file ? new self($file) : null;
    }

    // Because a run that stops before its gates writes no raw report, a file an earlier run left there must go first, and a consumer could read it as this run's result when it cannot.
    public static function removeEarlier(): bool
    {
        $file = getenv(self::VARIABLE);

        if (!is_string($file) || '' === $file || (!is_file($file) && !is_link($file))) {
            return true;
        }

        return @unlink($file);
    }

    /**
     * @param list<string>     $failed
     * @param list<GateReport> $reports
     */
    public function write(array $failed, array $reports): void
    {
        $tests = [];

        foreach ($reports as $report) {
            $tests = [...$tests, ...$report->tests];
        }

        $raw = json_encode(['failed' => $failed, 'tests' => array_values(array_unique($tests))], GateResult::JSON_FLAGS | JSON_INVALID_UTF8_SUBSTITUTE);

        $this->publish($raw);
    }

    // Because a reader must never see half a report, the bytes go to a file beside the target first and replace it only once all of them are written; that file has a short name of its own, since a suffix on a long target name would pass the filename limit.
    private function publish(string $raw): void
    {
        $partial = dirname($this->file).'/.raw-'.bin2hex(random_bytes(6)).'.partial';
        $handle = @fopen($partial, 'x');

        if (false === $handle) {
            return;
        }

        $written = @fwrite($handle, $raw);
        $closed = fclose($handle);

        if (strlen($raw) !== $written || !$closed || !@rename($partial, $this->file)) {
            @unlink($partial);
        }
    }
}
