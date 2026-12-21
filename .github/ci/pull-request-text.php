<?php

declare(strict_types=1);

use Intakt\Gates\OtherProjectReferences;

// Because the reader needs only the classes beside it, the check runs without Composer's packages or a network.
spl_autoload_register(static function (string $class): void {
    require dirname(__DIR__, 2).'/config/gates/src/'.substr($class, strlen('Intakt\\Gates\\')).'.php';
});

$path = is_string($argv[1] ?? null) ? $argv[1] : '';
$event = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
$request = is_array($event) ? ($event['pull_request'] ?? null) : null;
$body = is_array($request) ? ($request['body'] ?? '') : '';
if (!is_array($request) || !is_string($request['title'] ?? null) || !is_string($body)) {
    fwrite(STDERR, "pull request text: the event holds no readable pull request\n");
    exit(1);
}

$failed = false;
foreach (['title' => $request['title'], 'description' => $body] as $field => $text) {
    foreach (new OtherProjectReferences()->in($text) as [$line, $reference]) {
        $failed = true;
        fwrite(STDERR, sprintf("%s line %d: %s\n", $field, $line, match ($reference) {
            null => 'could not read it for references to another project; shorten or simplify the line',
            OtherProjectReferences::AFTER_AN_ADDRESS => 'a reference right after an address may link another project; put the address in backticks or add <!-- upstream-link: <reason> --> on its line',
            default => $reference.' links another project; put it in backticks or add <!-- upstream-link: <reason> --> on its line',
        }));
    }
}

exit($failed ? 1 : 0);
