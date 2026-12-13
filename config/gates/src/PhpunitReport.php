<?php

declare(strict_types=1);

namespace Intakt\Gates;

final class PhpunitReport
{
    private const string ENTRY = '/^\d+\) (.+)\R((?:.+(?:\R|\z))*)/m';

    /**
     * @return list<string>
     */
    public static function findings(string $run, ProcessResult $result): array
    {
        if ($result->succeeded()) {
            return [];
        }

        preg_match_all(self::ENTRY, $result->output, $entries, PREG_SET_ORDER);

        if ([] === $entries) {
            return [$run.': phpunit exited with code '.$result->exitCode.': '.self::reason($result)];
        }

        return array_map(static fn (array $entry): string => self::finding($run, $entry[1], trim($entry[2])), $entries);
    }

    // Because the raw report names tests and never what they said, each id is built from a failed JUnit testcase name alone and never copied from console text, where a numbered line in an earlier message can look like a later test's header.
    /**
     * @param list<string> $failed
     *
     * @return list<string>
     */
    public static function testIds(array $failed): array
    {
        return array_values(array_unique(array_map(self::headerPrefix(...), $failed)));
    }

    /**
     * @return list<string>
     */
    public static function listingDiagnostics(string $run, string $eventsLog): array
    {
        $events = is_readable($eventsLog) ? file_get_contents($eventsLog) : false;

        if (false === $events) {
            return [$run.': phpunit listed its test files without writing its events log'];
        }

        // Because PHPUnit leaves a test file it cannot load out of the list without a word, only its event log tells, and the workers would never run it.
        preg_match_all('/^Test Runner Triggered (?!Garbage Collection)(.+)$/m', $events, $triggered);

        return array_map(static fn (string $event): string => $run.': '.$event, $triggered[1]);
    }

    private static function reason(ProcessResult $result): string
    {
        if ('' !== trim($result->errors)) {
            return $result->firstErrorLine();
        }

        $lines = preg_split('/\R/', trim($result->output));

        return false === $lines ? '' : (string) end($lines);
    }

    // Because the JUnit log names a data set `m with data set #0` or `m with data set "name"` where the header names the test `m#0` or `m@name`, and the provider values after it are data, not the name.
    private static function headerPrefix(string $case): string
    {
        if (1 === preg_match('/^(\S+::\S+) with data set #(\d+)/', $case, $parts)) {
            return $parts[1].'#'.$parts[2];
        }

        if (1 === preg_match('/^(\S+::\S+) with data set "(.*)"/s', $case, $parts)) {
            return $parts[1].'@'.$parts[2];
        }

        return 1 === preg_match('/^\S+::\S+/', $case, $parts) ? $parts[0] : $case;
    }

    private static function finding(string $run, string $test, string $message): string
    {
        return '' === $message ? $run.': '.$test : $run.': '.$test.': '.$message;
    }
}
