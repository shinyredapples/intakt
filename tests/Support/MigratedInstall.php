<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// An install folder with a migrated SQLite database and a compiled container, prepared once per test process and copied for each test, because compiling and migrating took most of the time of such a test.
final readonly class MigratedInstall
{
    private const int SECONDS_TO_PREPARE = 60;

    private function __construct(public string $prepared)
    {
    }

    public static function ofThisProcess(): self
    {
        $folder = FolderOfThisProcess::named('migrated-install');
        $install = new self($folder->path);

        if (!$folder->exists()) {
            $folder->removeAtTheEnd();
            $install->prepare();
        }

        return $install;
    }

    // The compiled container finds these folders from its own place, so a copy uses the copy's as long as they keep their names.
    /**
     * @return array<string, string>
     */
    public static function environment(string $directory): array
    {
        return [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            'DATABASE_URL' => 'sqlite:///'.$directory.'/intakt.db',
            'APP_CACHE_DIR' => $directory.'/cache',
            'APP_LOG_DIR' => $directory.'/log',
            'APP_SHARE_DIR' => $directory.'/share',
        ];
    }

    public function copyTo(string $directory): void
    {
        new Filesystem()->mirror($this->prepared, $directory);
    }

    private function prepare(): void
    {
        // Under another name until it is complete, so a failed run is never copied from.
        $partial = $this->prepared.'.partial';
        new Filesystem()->mkdir($partial);

        try {
            $migrate = new Process([PHP_BINARY, 'bin/console', 'doctrine:migrations:migrate', '--no-interaction'], dirname(__DIR__, 2), self::environment($partial), timeout: self::SECONDS_TO_PREPARE);
            $migrate->run();

            if (!$migrate->isSuccessful()) {
                throw new RuntimeException('The install could not be migrated: '.$migrate->getOutput().$migrate->getErrorOutput());
            }

            new Filesystem()->rename($partial, $this->prepared);
        } finally {
            new Filesystem()->remove($partial);
        }
    }
}
