<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobImages;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EngineAnswer;
use Intakt\Core\Job\Infrastructure\EngineJobImages;
use Intakt\Core\Job\Infrastructure\JobInstall;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(EngineJobImages::class)]
#[UsesClass(DockerEngine::class)]
#[UsesClass(JobInstall::class)]
#[UsesClass(DockerEngineFailed::class)]
#[UsesClass(EngineAnswer::class)]
final class EngineJobImagesTest extends KernelTestCase
{
    public function testATagIsIdentifiedByTheIdTheEngineNamesForItNow(): void
    {
        $id = 'sha256:'.str_repeat('cd', 32);
        $images = new EngineJobImages(new DockerEngine(new MockHttpClient(new MockResponse(json_encode(['Id' => $id], JSON_THROW_ON_ERROR))), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL)));

        self::assertSame($id, $images->idOf('intakt-job/alpha:review'));
    }

    public function testAnImageTheEngineDoesNotKnowIsRefusedWithTheEnginesMessage(): void
    {
        $images = new EngineJobImages(new DockerEngine(new MockHttpClient(new MockResponse('{"message":"No such image: intakt-job/alpha:review"}', ['http_code' => 404])), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL)));

        $this->expectExceptionObject(DockerEngineFailed::refused('images/intakt-job%2Falpha%3Areview/json', 404, 'No such image: intakt-job/alpha:review'));

        $images->idOf('intakt-job/alpha:review');
    }

    public function testTheContainerAnswersJobImagesWithTheEnginesLookup(): void
    {
        self::assertInstanceOf(EngineJobImages::class, self::getContainer()->get(JobImages::class));
    }
}
