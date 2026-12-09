<?php

declare(strict_types=1);

// A deploy owner in a process and kernel of its own, so tests and the running-install demonstration contend for the deploy lock the way two deploys do.
// `own <until>` places the deploy drain, prints `owner` and keeps the ownership until its input closes; a refused deploy prints `refused` and exits with 1.
// `demo` starts such an owner and runs intakt:undrain while it lives and again after it was killed, printing each output and exit status.

use Intakt\Core\Budget\UseCase\Drain\DeployDrain;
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
    $owner = new Process([PHP_BINARY, __FILE__, 'own', '2999-01-01T00:00Z']);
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
    echo '$ kill -KILL ', $pid, ': owner ended by signal ', $owner->getTermSignal(), PHP_EOL;
    $undrain();

    exit(0);
}

$kernel = new Kernel('test', false);
$kernel->boot();
$drain = $kernel->getContainer()->get('test.intakt.deploy_drain');
assert($drain instanceof DeployDrain);

try {
    $ownership = $drain->place(new DateTimeImmutable($argv[2] ?? '2999-01-01T00:00Z'));
} catch (OneDeployAtATime $refused) {
    echo 'refused: ', $refused->getMessage(), PHP_EOL;

    exit(1);
}

echo 'owner', PHP_EOL;
stream_get_contents(STDIN);
$ownership->release();
