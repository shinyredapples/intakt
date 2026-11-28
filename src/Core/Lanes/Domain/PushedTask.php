<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Doctrine\ORM\Mapping as ORM;

// A task a slot built and pushed, kept so that no slot takes it again: its pull request waits for review, and the work source offers a task with an open pull request first, as a rework, which would otherwise stop the lane at its own finished work.
#[ORM\Entity]
#[ORM\Table(name: 'lanes_pushed_task')]
final readonly class PushedTask
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public string $project,
        #[ORM\Id]
        #[ORM\Column]
        public int $task,
    ) {
    }
}
