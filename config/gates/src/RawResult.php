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

    // Because a run that stops before its gates (a refused option, a missing tool) writes no raw report, a file an earlier run left must not read as this run's result.
    public function removeEarlier(): void
    {
        if (is_file($this->file) || is_link($this->file)) {
            @unlink($this->file);
        }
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

        @file_put_contents($this->file, $raw);
    }
}
