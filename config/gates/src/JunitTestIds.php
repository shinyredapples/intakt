<?php

declare(strict_types=1);

namespace Intakt\Gates;

use DOMDocument;
use DOMElement;
use DOMXPath;

final class JunitTestIds
{
    // Because only a testcase with a failure or an error in the JUnit log failed, a numbered line in an assertion message that names a passing test never counts.
    /**
     * @param list<string> $reports
     *
     * @return list<string>
     */
    public static function failedIn(array $reports): array
    {
        $ids = [];

        foreach ($reports as $report) {
            $ids = [...$ids, ...self::failedCasesIn($report)];
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>
     */
    private static function failedCasesIn(string $report): array
    {
        $document = new DOMDocument();

        // Because one assertion message can pass libxml's 10 MiB text node limit, and PHPUnit already built this log in memory, the limit is lifted rather than losing every id in the log.
        if (!is_file($report) || !@$document->load($report, LIBXML_NONET | LIBXML_PARSEHUGE)) {
            return [];
        }

        $found = new DOMXPath($document)->query('//testcase[@class and @name][failure or error]');
        $ids = [];

        foreach (false === $found ? [] : $found as $case) {
            if ($case instanceof DOMElement) {
                $ids[] = $case->getAttribute('class').'::'.$case->getAttribute('name');
            }
        }

        return $ids;
    }
}
