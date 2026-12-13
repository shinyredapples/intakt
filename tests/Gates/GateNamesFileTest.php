<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CheckCommand;
use Intakt\Gates\ProcessRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CheckCommand::class)]
#[UsesClass(ProcessRunner::class)]
final class GateNamesFileTest extends TestCase
{
    private const string HOME = __DIR__.'/../..';

    public function testTheGateNamesFileListsTheGateOrderOneNamePerLine(): void
    {
        $order = $this->gateOrder();

        self::assertNotSame([], $order);
        self::assertSame(implode("\n", $order)."\n", file_get_contents(self::HOME.'/config/gates/gate-names.txt'));
    }

    /**
     * @return list<string>
     */
    private function gateOrder(): array
    {
        $run = new ProcessRunner()->run(['php', self::HOME.'/bin/check', '--static-gates'], self::HOME);
        self::assertSame(0, $run->exitCode, $run->errors);

        $list = json_decode($run->output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($list);
        $order = $list['order'] ?? null;
        self::assertIsArray($order);

        return array_values(array_filter($order, is_string(...)));
    }
}
