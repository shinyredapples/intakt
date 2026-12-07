<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Notifier;

use Intakt\Plugin\Notifier\Contract\Delivery;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\Notifier;

// Answers each push with the next scripted delivery, the last one repeating, and keeps every notice it was given.
final class ScriptedNotifier implements Notifier
{
    /** @var list<Notice> */
    public array $pushed = [];

    /** @var list<Delivery> */
    private array $deliveries;

    public function __construct(Delivery ...$deliveries)
    {
        $this->deliveries = [] === $deliveries ? [Delivery::delivered('scripted')] : array_values($deliveries);
    }

    public function deliver(Notice $notice): Delivery
    {
        $this->pushed[] = $notice;

        return 1 < count($this->deliveries) ? array_shift($this->deliveries) : $this->deliveries[0];
    }
}
