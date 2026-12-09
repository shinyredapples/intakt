<?php

declare(strict_types=1);

// A deploy owner in a process and kernel of its own, because only such a process contends for the deploy lock the way a second deploy does.

use Intakt\Core\Budget\UseCase\Drain\OneDeployAtATime;
use Intakt\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';
new Dotenv()->bootEnv($root.'/.env');

if ('demo' === ($argv[1] ?? null)) {
    $console = static function (string ...$arguments) use ($root): void {
        $run = new Process([PHP_BINARY, $root.'/bin/console', ...$arguments, '--no-ansi']);
        $run->run();
        echo '$ bin/console ', implode(' ', $arguments), PHP_EOL, trim($run->getOutput().$run->getErrorOutput()), PHP_EOL, 'exit status ', $run->getExitCode(), PHP_EOL;
    };
    $console('doctrine:migrations:migrate', '--no-interaction', '--quiet');
    $owner = new Process([PHP_BINARY, __FILE__, 'own', '2999-01-01T00:00Z', 'child']);
    $owner->setInput(new InputStream());
    $owner->start();
    $owner->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
    $pid = $owner->getPid();
    echo '$ deploy owner (pid ', $pid, '): ', $owner->getOutput(), $owner->getErrorOutput();
    $undrain = static function () use ($console): void {
        $console('intakt:undrain');
        $console('dbal:run-sql', 'SELECT hold, until FROM budget_owner_hold');
    };
    $undrain();
    $owner->signal(SIGKILL);
    $owner->wait();
    $child = (int) preg_replace('/\D/', '', $owner->getOutput());
    echo '$ kill -KILL ', $pid, ': owner ended by signal ', $owner->getTermSignal(), ', its child ', $child, ' alive: ', posix_kill($child, 0) ? 'yes' : 'no', PHP_EOL;
    $undrain();
    posix_kill($child, SIGKILL);

    exit(0);
}

$kernel = new Kernel('test', false);
$kernel->boot();
$drain = $kernel->getContainer()->get('test.intakt.deploy_drain');
$until = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i\Z', $argv[2] ?? '', new DateTimeZone('UTC'));

if (false === $until) {
    echo 'usage: deploy-owner.php own <YYYY-MM-DDTHH:MMZ> [child] | demo', PHP_EOL;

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
