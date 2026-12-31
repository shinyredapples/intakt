<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Tests\Support\FolderOfThisProcess;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

// The tables the migrations build, with only the rows they write. The migrations run once per test process, because running them all took about a second per test on SQLite and four on a server. Later tests get a copy of the SQLite file they left, or the server's kept tables with only the rows they wrote.
final class MigratedDatabase
{
    private const string FILE = '/migrated.db';

    public static function in(KernelInterface $kernel): void
    {
        $container = $kernel->getContainer()->get('test.service_container');
        $connection = $container->get('doctrine.dbal.default_connection');

        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::onAServer($kernel, $container, $connection);

            return;
        }

        $file = self::sqliteFile($connection);

        if (null === $file) {
            self::migrate($kernel, $container);

            return;
        }

        $folder = FolderOfThisProcess::named('migrated-database');

        if (!is_file($folder->path.self::FILE)) {
            self::migrate($kernel, $container);
            $folder->removeAtTheEnd();
            // Under another name first, because a copy that broke off would otherwise pass for the finished file in every later test.
            new Filesystem()->copy($file, $folder->path.self::FILE.'.part');
            new Filesystem()->rename($folder->path.self::FILE.'.part', $folder->path.self::FILE);

            return;
        }

        $connection->close();
        // With the journals, because SQLite would play one of the replaced file back into the new one.
        new Filesystem()->remove([$file.'-journal', $file.'-wal', $file.'-shm']);
        new Filesystem()->copy($folder->path.self::FILE, $file, true);
    }

    private static function onAServer(KernelInterface $kernel, ContainerInterface $container, Connection $connection): void
    {
        $kept = new KeptMigrations($connection);

        if (!$kept->restored()) {
            self::migrate($kernel, $container);
            $kept->remember();
        }
    }

    private static function sqliteFile(Connection $connection): ?string
    {
        $file = $connection->fetchOne("SELECT file FROM pragma_database_list WHERE name = 'main'");

        // Because a database in memory has no file to copy, every test that uses one runs the migrations itself.
        return is_string($file) && '' !== $file ? $file : null;
    }

    private static function migrate(KernelInterface $kernel, ContainerInterface $container): void
    {
        EmptyDatabase::in($container);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);
        $console->run(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        $console->assertCommandIsSuccessful($console->getDisplay());
        $connection = $container->get('doctrine.dbal.default_connection');

        // Closed, because MySQL and MariaDB commit at every DDL statement, which leaves the migrations' transactions counted as open. A SQLite database in memory stays open, because it ends with its connection.
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform || null !== self::sqliteFile($connection)) {
            $connection->close();
        }
    }
}
