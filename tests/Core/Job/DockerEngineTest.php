<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EngineAnswer;
use Intakt\Core\Job\Infrastructure\InstallLabels;
use Intakt\Core\Job\Infrastructure\JobContainer;
use Intakt\Core\Job\Infrastructure\JobInstall;
use Intakt\Core\Job\Infrastructure\JobNetwork;
use Intakt\Core\Job\Infrastructure\SweepScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(DockerEngine::class)]
#[CoversClass(DockerEngineFailed::class)]
#[CoversClass(EngineAnswer::class)]
#[UsesClass(JobContainer::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobInstall::class)]
#[UsesClass(InstallLabels::class)]
#[UsesClass(JobNetwork::class)]
final class DockerEngineTest extends TestCase
{
    public function testOnlyContainersOfThisInstallAreListedAndUnlabeledOnesOnlyWhenLegacyIsAsked(): void
    {
        $listing = json_encode([
            ['Id' => 'abc123', 'Labels' => ['intakt.job' => 'build-1', 'intakt.install' => FakeDockerEngine::INSTALL_ID]],
            ['Id' => 'abc456', 'Labels' => ['intakt.job' => 'build-2']],
            ['Id' => 'def456', 'Labels' => ['intakt.job' => 'build-3', 'intakt.install' => FakeDockerEngine::OTHER_INSTALL_ID]],
            ['Id' => 'def789', 'Labels' => ['intakt.job' => 'build-4', 'intakt.install' => '']],
        ], JSON_THROW_ON_ERROR);

        self::assertEquals([new JobContainer('abc123', new JobId('build-1'))], $this->engineAnswering($listing)->jobContainers());
        self::assertEquals([new JobContainer('abc123', new JobId('build-1')), new JobContainer('abc456', new JobId('build-2'))], $this->engineAnswering($listing)->jobContainers(SweepScope::WithUnlabeled));
    }

    public function testOnlyNetworksOfThisInstallAreListedWithTheirIdsAndUnlabeledOnesOnlyWhenLegacyIsAsked(): void
    {
        $listing = json_encode([
            ['Id' => 'feed01', 'Name' => 'intakt-job-build-1', 'Labels' => ['intakt.job' => 'build-1', 'intakt.install' => FakeDockerEngine::INSTALL_ID]],
            ['Id' => 'feed02', 'Name' => 'intakt-job-build-2', 'Labels' => ['intakt.job' => 'build-2']],
            ['Id' => 'feed03', 'Name' => 'intakt-job-build-3', 'Labels' => ['intakt.job' => 'build-3', 'intakt.install' => FakeDockerEngine::OTHER_INSTALL_ID]],
        ], JSON_THROW_ON_ERROR);

        self::assertEquals([new JobNetwork('feed01', 'intakt-job-build-1', new JobId('build-1'))], $this->engineAnswering($listing)->jobNetworks());
        self::assertEquals([new JobNetwork('feed01', 'intakt-job-build-1', new JobId('build-1')), new JobNetwork('feed02', 'intakt-job-build-2', new JobId('build-2'))], $this->engineAnswering($listing)->jobNetworks(SweepScope::WithUnlabeled));
    }

    public function testAListedNetworkIdThatCouldLeaveTheApiPathIsRefused(): void
    {
        $engine = $this->engineAnswering(json_encode([['Id' => '../containers', 'Name' => 'intakt-job-build-1', 'Labels' => ['intakt.job' => 'build-1']]], JSON_THROW_ON_ERROR));

        $this->expectExceptionObject(DockerEngineFailed::unexpected('networks'));

        $engine->jobNetworks(SweepScope::WithUnlabeled);
    }

    public function testOnlyContainersLabeledWithAPlainJobIdAreListed(): void
    {
        $engine = $this->engineAnswering(json_encode([
            ['Id' => 'abc123', 'Labels' => ['intakt.job' => 'build-1']],
            ['Id' => 'def456', 'Labels' => ['intakt.job' => '../etc']],
            ['Id' => 'fed789', 'Labels' => []],
        ], JSON_THROW_ON_ERROR));

        self::assertEquals([new JobContainer('abc123', new JobId('build-1'))], $engine->jobContainers(SweepScope::WithUnlabeled));
    }

    public function testAContainerIdThatCouldLeaveTheApiPathIsRefused(): void
    {
        $engine = $this->engineAnswering('{"Id":"../../images"}', 201);

        $this->expectExceptionObject(DockerEngineFailed::unexpected('containers/create'));

        $engine->create('intakt-job-build-1', []);
    }

    public function testARefusalCarriesTheEnginesMessage(): void
    {
        $engine = $this->engineAnswering('{"message":"No such image: sample:latest"}', 404);

        $this->expectExceptionObject(DockerEngineFailed::refused('containers/create', 404, 'No such image: sample:latest'));

        $engine->create('intakt-job-build-1', []);
    }

    public function testAnEngineThatRefusesToStartAContainerRefusedTheContainer(): void
    {
        try {
            $this->engineAnswering('{"message":"error while mounting the volume"}', 500)->start('abc123');
            self::fail('A refused start must fail.');
        } catch (DockerEngineFailed $failure) {
            self::assertTrue($failure->refusedTheContainer());
        }
    }

    public function testARefusalOfAnyOtherCallIsNoRefusedContainer(): void
    {
        foreach (['containers/json', 'containers/abc123/json', 'containers/abc123/kill', 'containers/wait', 'containers/abc123/logs', 'networks/create'] as $call) {
            self::assertFalse(DockerEngineFailed::refused($call, 500, 'containers/create')->refusedTheContainer(), $call);
        }

        self::assertFalse(DockerEngineFailed::unexpected('containers/create')->refusedTheContainer());
    }

    public function testAListingThatIsNotAListIsRefused(): void
    {
        $engine = $this->engineAnswering('{"containers":[]}');

        $this->expectExceptionObject(DockerEngineFailed::unexpected('containers/json'));

        $engine->jobContainers();
    }

    #[DoesNotPerformAssertions]
    public function testAContainerAlreadyGoneCountsAsRemoved(): void
    {
        $engine = $this->engineAnswering('{"message":"No such container"}', 404);

        $engine->remove('abc123');
    }

    public function testAWaitRefusedByTheEngineFails(): void
    {
        $engine = $this->engineAnswering('{"message":"No such container"}', 404);

        $this->expectExceptionObject(DockerEngineFailed::refused('containers/wait', 404, ''));

        $engine->waitForExit('abc123', 60);
    }

    public function testAWaitAnsweredWithAnExitCodeCountsAsAnAnswer(): void
    {
        self::assertTrue($this->engineAnswering('{"StatusCode":0}')->waitForExit('abc123', 60));
    }

    public function testAWaitAnsweredWithAnErrorCountsAsNoAnswer(): void
    {
        self::assertFalse($this->engineAnswering('{"StatusCode":-1,"Error":{"Message":"context canceled"}}')->waitForExit('abc123', 60));
    }

    public function testAWaitAnsweredWithoutAnExitCodeCountsAsNoAnswer(): void
    {
        self::assertFalse($this->engineAnswering('')->waitForExit('abc123', 60));
        self::assertFalse($this->engineAnswering('{"StatusCode":"0"}')->waitForExit('abc123', 60));
        self::assertFalse($this->engineAnswering('not json')->waitForExit('abc123', 60));
    }

    public function testRemovalAlsoRemovesTheContainersAnonymousVolumes(): void
    {
        $url = '';
        $engine = $this->engineRecording($url, '', 204);

        $engine->remove('abc123');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame(['force' => 'true', 'v' => 'true'], $query);
    }

    public function testAnImageWithoutVolumesDeclaresNone(): void
    {
        self::assertSame([], $this->engineAnswering('{"Config":{"Volumes":null}}')->imageVolumes('sample:latest'));
        self::assertSame([], $this->engineAnswering('{"Config":{}}')->imageVolumes('sample:latest'));
    }

    public function testTheVolumesAnImageDeclaresAreListed(): void
    {
        self::assertSame(['/data'], $this->engineAnswering('{"Config":{"Volumes":{"/data":{}}}}')->imageVolumes('sample:latest'));
    }

    public function testAnImageAnswerWithoutAConfigIsRefused(): void
    {
        $this->expectExceptionObject(DockerEngineFailed::unexpected('images/json'));

        $this->engineAnswering('{"Id":"sha256:abc"}')->imageVolumes('sample:latest');
    }

    public function testAnImageIsIdentifiedByTheIdTheEngineAnswers(): void
    {
        $id = 'sha256:'.str_repeat('ab', 32);

        self::assertSame($id, $this->engineAnswering(json_encode(['Id' => $id], JSON_THROW_ON_ERROR))->imageId('sample:review'));
    }

    public function testAnImageIdOutsideTheEnginesFormatIsRefused(): void
    {
        $this->expectExceptionObject(DockerEngineFailed::unexpected('images/json'));

        $this->engineAnswering('{"Id":"sample:review"}')->imageId('sample:review');
    }

    public function testAnImageAnswerWithoutAnIdIsRefused(): void
    {
        $this->expectExceptionObject(DockerEngineFailed::unexpected('images/json'));

        $this->engineAnswering('{"Config":{}}')->imageId('sample:review');
    }

    public function testTheImageNameIsEncodedIntoTheApiPath(): void
    {
        $url = '';
        $engine = $this->engineRecording($url, '{"Config":{"Volumes":null}}');

        $engine->imageVolumes('localhost:5000/sample:latest');

        self::assertSame('/v1.44/images/localhost%3A5000%2Fsample%3Alatest/json', parse_url($url, PHP_URL_PATH));
    }

    public function testTheStandardErrorLogAsksForStandardErrorAloneAndTheWholeLog(): void
    {
        $url = '';
        $engine = $this->engineRecording($url, '');

        $engine->standardErrorHead('abc123', 64);

        self::assertSame('/v1.44/containers/abc123/logs', parse_url($url, PHP_URL_PATH));
        self::assertSame('stderr=true', parse_url($url, PHP_URL_QUERY));
    }

    public function testTheStandardErrorLogIsReadWholeUpToItsLimit(): void
    {
        $engine = $this->engineAnswering(pack('CxxxN', 2, 8).'one two'."\n");

        self::assertSame("one two\n", $engine->standardErrorHead('abc123', 16));
    }

    public function testReadingTheStandardErrorLogStopsAtItsLimitAndKeepsTheStartOfACutFrame(): void
    {
        $answer = new MockResponse([pack('CxxxN', 2, 4).'one'."\n", pack('CxxxN', 2, 100).'two', str_repeat('x', 97)]);
        $engine = new DockerEngine(new MockHttpClient($answer), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));

        self::assertSame("one\ntw", $engine->standardErrorHead('abc123', 22));
    }

    public function testAHeaderTheLimitCutsIsDropped(): void
    {
        $engine = $this->engineAnswering(pack('CxxxN', 2, 4)."one\n".pack('CxxxN', 2, 4)."two\n");

        self::assertSame("one\n", $engine->standardErrorHead('abc123', 15));
    }

    public function testAStandardErrorLogTheEngineRefusesFails(): void
    {
        $engine = $this->engineAnswering('{"message":"configured logging driver does not support reading"}', 501);

        $this->expectExceptionObject(DockerEngineFailed::refused('containers/abc123/logs', 501, 'configured logging driver does not support reading'));

        $engine->standardErrorHead('abc123', 64);
    }

    public function testAWaitWithoutTheSocketFailsInsteadOfReadingAsADeadline(): void
    {
        $engine = new DockerEngine(new MockHttpClient(new MockResponse('{"StatusCode":0}')), FakeDockerEngine::SOCKET.'.missing', new JobInstall(FakeDockerEngine::INSTALL));

        $this->expectExceptionObject(DockerEngineFailed::noSocket(FakeDockerEngine::SOCKET.'.missing'));

        $engine->waitForExit('abc123', 60);
    }

    private function engineAnswering(string $body, int $status = 200): DockerEngine
    {
        return new DockerEngine(new MockHttpClient(new MockResponse($body, ['http_code' => $status])), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));
    }

    private function engineRecording(string &$url, string $body, int $status = 200): DockerEngine
    {
        $client = new MockHttpClient(static function (string $method, string $requested) use (&$url, $body, $status): MockResponse {
            $url = $requested;

            return new MockResponse($body, ['http_code' => $status]);
        });

        return new DockerEngine($client, FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));
    }
}
