<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use JsonException;

// Reads the summary line `bin/check` prints last (config/gates/src/CheckCommand.php), because a red job or step alone names no gate and several gates run in one step.
final readonly class CheckSummary
{
    private const string STAMP = '/^\x{FEFF}?\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2}) /u';
    private const string SUMMARY_START = '{"result":';
    private const string GATE = '/^[a-z][a-z0-9-]{0,63}\z/';
    private const string PASS = 'pass';
    private const string FAIL = 'fail';
    private const int DEPTH = 3;

    /**
     * @param iterable<string> $log
     *
     * @return list<string>
     *
     * @throws ForgeReadFailed
     */
    public function failedGatesIn(iterable $log): array
    {
        // The last one decides, because `bin/check` prints its own after everything the change under test can print.
        $last = null;
        foreach ($log as $line) {
            $text = $this->unstamped($line);
            if (str_starts_with($text, self::SUMMARY_START)) {
                $last = $text;
            }
        }

        return null === $last ? [] : $this->failedGatesOf($last);
    }

    private function unstamped(string $line): string
    {
        return (string) preg_replace(self::STAMP, '', rtrim($line, "\r\n"));
    }

    /**
     * @return list<string>
     *
     * @throws ForgeReadFailed
     */
    private function failedGatesOf(string $summary): array
    {
        try {
            $decoded = json_decode($summary, true, self::DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub logged a gate summary that is not JSON.', previous: $invalid);
        }

        $result = is_array($decoded) ? ($decoded['result'] ?? null) : null;
        $failed = is_array($decoded) ? ($decoded['failed'] ?? null) : null;
        if (!is_array($failed) || !array_is_list($failed)) {
            throw $this->withoutGateNames();
        }

        $gates = array_map($this->gateName(...), $failed);
        // Checked against each other, because `bin/check` never prints a pass that lists a gate or a failure that lists none.
        if ([self::PASS, []] !== [$result, $gates] && (self::FAIL !== $result || [] === $gates)) {
            throw new ForgeReadFailed('GitHub logged a gate summary whose result does not match its failed gates.');
        }

        return array_values(array_unique($gates));
    }

    private function withoutGateNames(): ForgeReadFailed
    {
        return new ForgeReadFailed('GitHub logged a gate summary without a list of gate names.');
    }

    /**
     * @throws ForgeReadFailed
     */
    private function gateName(mixed $gate): string
    {
        return is_string($gate) && 1 === preg_match(self::GATE, $gate) ? $gate : throw $this->withoutGateNames();
    }
}
