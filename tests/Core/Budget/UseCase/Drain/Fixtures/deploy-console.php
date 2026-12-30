<?php

declare(strict_types=1);

use Intakt\Core\Budget\UseCase\Drain\DeployGroupCleanup;
use Intakt\Kernel;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\InstallProcessTable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Dotenv\Dotenv;

// bin/console for DeployDrainTest, with the install's own commands and services; only the cleanup's process table leaves out the machine's other processes, because one that starts or ends during a scan would decide how the deploy ends.
require dirname(__DIR__, 6).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 6).'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();
stream_wrapper_register(InstallProcessTable::SCHEME, InstallProcessTable::class);
$kernel->getContainer()->get('test.service_container')->set('test.intakt.deploy_group_cleanup', new DeployGroupCleanup(processTable: InstallProcessTable::SCHEME.':///proc'));

new Application($kernel)->run(new ArgvInput());
