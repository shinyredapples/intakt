<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeOpening;
use Intakt\Plugin\Forge\Contract\OpenedChange;
use Intakt\Plugin\Forge\Contract\Opening;
use Intakt\Plugin\Forge\Contract\ProposedChange;
use LogicException;
use Override;
use Symfony\Component\Filesystem\Filesystem;

// GitHub's recorded answers for the pull request of a journey's task. It keeps what it was asked in the journey's folder, because the build worker that asks is another process than the journey that reads. Without a folder, every call goes to the test environment's own opener.
final readonly class ScriptedForge implements ChangeOpening
{
    public const string PULL_REQUEST = 'https://github.com/acme/alpha/pull/'.TaskRemote::PULL_REQUEST;
    private const string REQUESTS = 'opened-pull-requests.jsonl';

    public function __construct(
        private ChangeOpening $unarmed,
        private string $folder,
    ) {
    }

    // Nothing to refuse for the recorded project, because its recording lists no pull request of another account.
    #[Override]
    public function refuseForeignChange(ProposedChange $change): void
    {
        if ('' === $this->folder) {
            $this->unarmed->refuseForeignChange($change);

            return;
        }

        $this->refuseAnUnrecordedProject($change);
    }

    #[Override]
    public function openOrUpdate(ProposedChange $change): OpenedChange
    {
        if ('' === $this->folder) {
            return $this->unarmed->openOrUpdate($change);
        }

        $this->refuseAnUnrecordedProject($change);
        $request = ['head' => $change->branch, 'base' => $change->base, 'title' => $change->text->title, 'body' => $change->text->body];
        new Filesystem()->appendToFile($this->folder.'/'.self::REQUESTS, json_encode($request, JSON_THROW_ON_ERROR)."\n", true);

        return new OpenedChange(new ChangeId(self::PULL_REQUEST), Opening::Created);
    }

    /**
     * @return list<array<mixed>>
     */
    public static function requestsIn(string $folder): array
    {
        $file = $folder.'/'.self::REQUESTS;

        return is_file($file)
            ? array_map(static fn (string $line): array => (array) json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim((string) file_get_contents($file))))
            : [];
    }

    private function refuseAnUnrecordedProject(ProposedChange $change): void
    {
        if (TaskInstall::PROJECT !== $change->project) {
            throw new LogicException('The scripted forge has no recorded answer for the project '.$change->project.'.');
        }
    }
}
