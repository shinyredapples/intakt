<?php

declare(strict_types=1);

use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Kernel;
use Symfony\Component\Dotenv\Dotenv;

// A deploy's owner for DeployDrainTest: it claims the deploy through the container's own DeployOwnership, so the test proves the directory the install shares, and holds the claim until it is killed.
require dirname(__DIR__, 6).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 6).'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();
$options = getopt('', ['with-child']);
$withChild = false !== $options && array_key_exists('with-child', $options);

$kernel->getContainer()->get('test.service_container')->get(DeployOwnership::class)->whileOwned(static function () use ($withChild): void {
    echo "claimed\n";

    // A child that outlives this owner, as a deploy's command does once its owner is killed; it reports only after its exec, so a lock it could inherit would already be held.
    if ($withChild) {
        $child = proc_open(
            [PHP_BINARY, '-r', 'echo getmypid(), "\n"; sleep(600);'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        assert(false !== $child);
        echo 'child ', trim((string) fgets($pipes[1])), "\n";
    }

    sleep(600);
});
