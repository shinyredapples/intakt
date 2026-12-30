<?php

declare(strict_types=1);

use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Git\Contract\GitServices;
use Intakt\Core\Git\Infrastructure\GitBuildCheckout;
use Intakt\Core\Git\UseCase\PushBranch\PushBranch;
use Intakt\Core\HandBack\Contract\HandBackServices;
use Intakt\Plugin\Forge\Contract\ChangeOpening;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeOpener;
use Intakt\Tests\Core\Build\LocalRemoteCheckout;
use Intakt\Tests\Core\Build\LocalRemotePush;
use Intakt\Tests\Journeys\Support\ScriptedGitHub;
use Intakt\Tests\Journeys\Support\TaskForge;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ReferenceConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;

// Read while the container is built, because the stand-ins replace services for one journey's container and every other test container must keep its own.
return static function (ContainerConfigurator $container): void {
    $directory = getenv('INTAKT_JOURNEY_FORGE');

    if (!is_string($directory) || '' === $directory) {
        return;
    }

    // In the journey's own folder, because these name the install's volume otherwise.
    $container->parameters()
        ->set(GitServices::MIRRORS_DIRECTORY, $directory.'/mirrors')
        ->set(GitServices::SIGNING_KEY, $directory.'/signing_key')
        ->set(BuildServices::CLONES_DIRECTORY, $directory.'/builds')
        ->set(HandBackServices::DEPENDENCY_SNAPSHOTS_DIRECTORY, $directory.'/snapshots');

    $services = $container->services();
    $services->set(TaskForge::class)->args([$directory]);
    $services->set(ScriptedGitHub::class)->args([new ReferenceConfigurator(TaskForge::class), new ReferenceConfigurator('clock')]);
    // Under every client, so no request of the journey's processes leaves the machine, whichever client sends it.
    $services->set('intakt.test.journey_github', MockHttpClient::class)->decorate('http_client.transport')->args([new ReferenceConfigurator(ScriptedGitHub::class)]);

    $services->set(LocalRemoteCheckout::class)->decorate(GitBuildCheckout::class)->args([new ReferenceConfigurator('.inner'), $directory.'/remote.git']);
    $services->set(LocalRemotePush::class)->decorate(PushBranch::class)->args([new ReferenceConfigurator('.inner'), $directory.'/remote.git']);

    // GitHub's own class again, because the stand-in the other tests use opens nothing on a forge.
    $services->set('intakt.test.journey_change_opening', GitHubChangeOpener::class)->autowire()->decorate(ChangeOpening::class);
};
