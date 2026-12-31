<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

// The published page of upstream/README.md: its table of reproductions as cards, grouped by how each one stands.
final readonly class UpstreamPage
{
    private const string FOLDERS = 'https://github.com/shinyredapples/intakt/tree/main/upstream/';
    private const string MERGED = 'Fixed by Intakt';
    // The first pattern found in the status cell decides, so an own merged fix wins over the report it came from.
    private const array GROUPS = [
        self::MERGED => '/^(?!partly)[^;]*Intakt\'s, merged/',
        'Waiting for upstream' => '/Intakt\'s, open|^(?!.*fixed upstream).*Intakt\'s, reported/',
        'Fixed upstream by others' => '/fixed (?:upstream|by)/',
        'Looked into, nothing to send' => '//',
    ];

    public function markdown(string $readme): string
    {
        $cards = array_fill_keys(array_keys(self::GROUPS), []);
        $sent = [];

        foreach ($this->rows($readme) as [$project, $bug, $status]) {
            $group = (string) array_find_key(self::GROUPS, static fn (string $pattern): bool => 1 === preg_match($pattern, $status));
            $status = str_replace('['.$project.'#', '[#', $this->linked($status));
            $cards[$group][] = '<li markdown="span"><b>'.$project.'</b> '.str_replace('](', ']('.self::FOLDERS, $bug).'<small>'.$status.'</small></li>';

            if (self::MERGED === $group && 1 === preg_match('/\]\(([^)]+)\)/', $status, $link)) {
                $sent[$link[1]] = true;
            }
        }

        $page = "# Bugs found and fixed upstream\n\nIntakt leans hard on the open source projects it is built with, and that turns up bugs. Each one gets the smallest example that shows it. Where we can, we send the fix: ".count($sent).' pull requests are merged so far, fixing '.count($cards[self::MERGED])." bugs.\n";

        foreach (array_filter($cards) as $group => $items) {
            $page .= "\n## ".$group.' ('.count($items).")\n\n<ul class=\"reports\">\n".implode("\n", $items)."\n</ul>\n";
        }

        return $page;
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function rows(string $readme): array
    {
        preg_match_all('/^\| (?<project>[^|]+) \| (?<bug>\[.+?\]\([\w-]+\/\)) \| (?<status>.+) \|$/m', $readme, $rows, PREG_SET_ORDER);

        return array_map(static fn (array $row): array => [$row['project'], $row['bug'], $row['status']], $rows);
    }

    // Turns `owner/repo#1` into a link, and drops the notes that only help whoever keeps the table: comments, whose fix it is and when it was checked.
    private function linked(string $status): string
    {
        return ucfirst((string) preg_replace(
            ['/\s*<!--.*?-->/', '/, checked [\d-]+| \(checked [\d-]+\)/', '/Intakt\'s, /', '/`([\w.-]+\/[\w.-]+)#(\d+)`/'],
            ['', '', '', '[$1#$2](https://github.com/$1/issues/$2)'],
            $status,
        ));
    }
}
