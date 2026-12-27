<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use LogicException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// The egress proxy's own entrypoint and login gateway on this machine, before a local stand-in for the vendor; only Squid is a stand-in too, because no test machine needs one installed.
final readonly class LocalEgressProxy
{
    // Beside the folder and not in it, because the scripted build job removes the folder before each job and the account stays refused; JSON of each refused `Authorization` value and the headers of its 429, or of another status under `:status`.
    public const string LIMITS = '-limits.json';

    private const string IMAGE_DIRECTORY = __DIR__.'/../../../docker/egress-proxy';

    private function __construct(
        private string $folder,
        private Process $vendor,
        private Process $proxy,
    ) {
    }

    /**
     * @param array<string, string> $proxyEnvironment
     */
    public static function start(string $folder, array $proxyEnvironment): self
    {
        $files = new Filesystem();
        $files->mkdir($folder.'/run');
        // Leaves a file, because the entrypoint's shell held the login in its environment until this took its place.
        $files->dumpFile($folder.'/bin/squid', "#!/bin/sh\n: > '{$folder}/squid-runs'\nexec sleep 300\n");
        $files->chmod($folder.'/bin/squid', 0o755);

        $vendor = new Process(
            [self::node(), __DIR__.'/Fixtures/local-vendor.mjs', $folder.'/requests', $folder.self::LIMITS],
            env: self::only([]),
            timeout: 300,
        );
        $vendor->start();
        $vendor->waitUntil(static fn (): bool => str_contains($vendor->getOutput(), "\n"));
        $environment = [...$proxyEnvironment, 'PATH' => $folder.'/bin:'.dirname(self::node()).':'.getenv('PATH')];

        // The test's upstream and a free port, because the real ones are the vendor and a port only a container has to itself.
        if (isset($environment['INTAKT_EGRESS_LOGIN_UPSTREAM'])) {
            $environment = [...$environment, 'INTAKT_EGRESS_LOGIN_UPSTREAM' => 'http://127.0.0.1:'.trim($vendor->getOutput()), 'INTAKT_EGRESS_LOGIN_PORT' => '0'];
        }

        // In a session of its own, so stop() ends the gateway the entrypoint left running beside Squid too.
        $proxy = new Process(
            ['setsid', '/bin/sh', '-c', self::entrypoint($folder)],
            env: self::only($environment),
            timeout: 300,
        );
        $proxy->start();
        $started = new self($folder, $vendor, $proxy);
        $started->awaitStarted(isset($environment['INTAKT_EGRESS_LOGIN_UPSTREAM']));

        return $started;
    }

    public static function canRun(): bool
    {
        return null !== new ExecutableFinder()->find('node');
    }

    public function address(): string
    {
        return 1 === preg_match('/listens on port (\d+)$/m', $this->output(), $port) ? 'http://127.0.0.1:'.$port[1] : throw new LogicException('The proxy has no login gateway.');
    }

    public function output(): string
    {
        return $this->proxy->getOutput().$this->proxy->getErrorOutput();
    }

    // Alone, because the orchestrator reads only this stream of the proxy's container (DockerEngine::logs()).
    public function standardOutput(): string
    {
        return $this->proxy->getOutput();
    }

    // Kept as the lines the vendor wrote, because each test reads other fields of a request.
    /**
     * @return list<string>
     */
    public function requests(): array
    {
        return is_file($this->folder.'/requests') ? explode("\n", trim(new Filesystem()->readFile($this->folder.'/requests'))) : [];
    }

    // Before stop(), so a test sees what the gateway answers once the vendor is gone.
    public function stopVendor(): void
    {
        $this->vendor->stop(0);
    }

    public function stop(): void
    {
        $this->stopVendor();
        $session = $this->proxy->getPid();

        if (null !== $session) {
            posix_kill(-$session, SIGKILL);
        }

        $this->proxy->stop(0);
    }

    private static function node(): string
    {
        return new ExecutableFinder()->find('node') ?? throw new LogicException('The login gateway needs node.');
    }

    // Without the variables Symfony's Process would pass on, because the test holds the login in one of them.
    /**
     * @param array<string, string> $environment
     *
     * @return array<string, string|false>
     */
    private static function only(array $environment): array
    {
        return [...array_fill_keys(array_filter(array_keys([...getenv(), ...$_ENV, ...$_SERVER]), is_string(...)), false), ...$environment];
    }

    private static function entrypoint(string $folder): string
    {
        $files = new Filesystem();
        $script = $files->readFile(self::IMAGE_DIRECTORY.'/entrypoint.sh');

        return str_replace(['/run/squid/', '/usr/local/lib/intakt/'], [$folder.'/run/', self::IMAGE_DIRECTORY.'/'], $script);
    }

    // The gateway listens only once it has read the login to its end, and Squid takes the entrypoint's place last, so nothing that held the login in its environment runs any more.
    private function awaitStarted(bool $withGateway): void
    {
        $deadline = hrtime(true) + 20_000_000_000;

        while (!is_file($this->folder.'/squid-runs') || ($withGateway && !str_contains($this->output(), 'listens on port'))) {
            if (hrtime(true) > $deadline || !$this->proxy->isRunning()) {
                $output = $this->output();
                $this->stop();

                throw new LogicException('The proxy did not start: '.$output);
            }

            usleep(10_000);
        }
    }
}
