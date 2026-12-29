<?php

declare(strict_types=1);

use Symfony\AI\Platform\Bridge\ClaudeCode\RawProcessResult;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\Component\Process\Process;

// Exactly what the CLI writes without a login (2.1.337), cut to the fields that matter: no `errors`, and the reason only in `result`.
$reason = 'Not logged in · Please run /login';
$output = json_encode(['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'result' => $reason], JSON_THROW_ON_ERROR);

$readers = [
    'getData()' => static fn (RawProcessResult $result): array => $result->getData(),
    'getDataStream()' => static fn (RawProcessResult $result): array => iterator_to_array($result->getDataStream()),
];
$failed = false;

foreach ($readers as $name => $read) {
    $process = new Process(['sh', '-c', 'printf "%s\n" "$0"; exit 1', $output]);
    $process->start();
    $message = 'no exception';

    try {
        $read(new RawProcessResult($process));
    } catch (RuntimeException $failure) {
        $message = $failure->getMessage();
    }

    echo $name, ': ', $message, PHP_EOL;
    $failed = $failed || !str_contains($message, $reason);
}

if ($failed) {
    echo 'The reason in the result text is lost: ', $reason, PHP_EOL;
    exit(1);
}

echo 'REPRODUCTION PASSES', PHP_EOL;
