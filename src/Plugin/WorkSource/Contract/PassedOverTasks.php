<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PassedOverTasks
{
    /** @var list<int> */
    private array $numbers;

    public function __construct(int ...$numbers)
    {
        $this->numbers = array_values($numbers);
    }

    public function contains(int $task): bool
    {
        return in_array($task, $this->numbers, true);
    }

    #[NoDiscard]
    public function with(int $task): self
    {
        return new self(...[...$this->numbers, $task]);
    }
}
