<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Build\Contract\TaskBuildEnd;
use Intakt\Core\Build\Contract\TaskBuildOrder;
use Intakt\Core\Build\Contract\TaskBuilds;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\SlotTask;
use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

// One clone folder per slot, removed before each build, because a build clones into a folder that must not exist yet and a killed worker leaves its clone behind.
final readonly class SlotBuilds
{
    public function __construct(
        private TaskBuilds $builds,
        private Filesystem $files,
        #[Autowire(param: LanesServices::CLONES_DIRECTORY)]
        private string $clones,
    ) {
    }

    #[NoDiscard('a slot must know whether the build started')]
    public function endOf(BuildSlot $slot, SlotTask $task): TaskBuildEnd
    {
        $directory = $this->clones.'/slot-'.$slot->number;
        $this->files->remove($directory);

        return $this->builds->build(new TaskBuildOrder($task->lane->project, $task->number, $task->lane->remote, $task->branch(), $directory, $task->lane->image));
    }
}
