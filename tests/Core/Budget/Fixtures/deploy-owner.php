<?php

declare(strict_types=1);

// A deploy owner in a process and kernel of its own, because only such a process contends for the deploy lock the way a second deploy does.

use Intakt\Core\Budget\UseCase\Drain\OneDeployAtATime;
use Intakt\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';
new Dotenv()->bootEnv($root.'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();
$drain = $kernel->getContainer()->get('test.intakt.deploy_drain');
$until = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i\Z', $argv[2] ?? '', new DateTimeZone('UTC'));

if ('own' !== ($argv[1] ?? null) || false === $until) {
    echo 'usage: deploy-owner.php own <YYYY-MM-DDTHH:MMZ> [child]', PHP_EOL;

    exit(2);
}

try {
    $ownership = $drain->place($until);
} catch (OneDeployAtATime $refused) {
    echo 'refused: ', $refused->getMessage(), PHP_EOL;

    exit(1);
}

// A child like the commands a deploy runs, so a test can kill the owner while the child lives on.
if ('child' === ($argv[3] ?? null)) {
    $child = new Process(['sleep', '60']);
    $child->start();
    echo 'owner child ', $child->getPid(), PHP_EOL;
} else {
    echo 'owner', PHP_EOL;
}

stream_get_contents(STDIN);
$ownership->release();
