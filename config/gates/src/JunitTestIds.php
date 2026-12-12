<?php

declare(strict_types=1);

namespace Intakt\Gates;

use DOMDocument;
use DOMElement;
use DOMXPath;

final class JunitTestIds
{
    // Because PHPUnit names a test in its JUnit log as its result printer names it, `class::name` here equals the `N) ` header of the same test.
    /**
     * @param list<string> $reports
     *
     * @return list<string>
     */
    public static function ranIn(array $reports): array
    {
        $ids = [];

        foreach ($reports as $report) {
            $ids = [...$ids, ...self::idsIn($report)];
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>
     */
    private static function idsIn(string $report): array
    {
        $document = new DOMDocument();

        if (!is_file($report) || !@$document->load($report, LIBXML_NONET)) {
            return [];
        }

        $found = new DOMXPath($document)->query('//testcase[@class and @name]');
        $ids = [];

        foreach (false === $found ? [] : $found as $case) {
            if ($case instanceof DOMElement) {
                $ids[] = $case->getAttribute('class').'::'.$case->getAttribute('name');
            }
        }

        return $ids;
    }
}
