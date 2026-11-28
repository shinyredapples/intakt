<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\Architecture\EveryClass;
use Intakt\Gates\Architecture\Rules\ListenersUseAttributes;
use Intakt\Gates\ArchitectureGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(ListenersUseAttributes::class)]
#[UsesClass(ArchitectureGate::class)]
#[UsesClass(EveryClass::class)]
final class ListenersUseAttributesTest extends SandboxTestCase
{
    private const string FINDING = 'declare each listener method with #[AsEventListener] instead of implementing EventSubscriberInterface';

    public function testAClassImplementingEventSubscriberInterfaceFailsTheArchitectureGate(): void
    {
        $this->assertRejectedBy('architecture', 'listener-subscriber', self::FINDING);
    }

    public function testTheKernelImplementingEventSubscriberInterfaceThroughAnAliasFailsTheArchitectureGate(): void
    {
        $this->assertRejectedBy('architecture', 'listener-subscriber-in-kernel', self::FINDING);
    }

    public function testTheKernelImplementingAnInterfaceThatExtendsEventSubscriberInterfaceFailsTheArchitectureGate(): void
    {
        $this->assertRejectedBy('architecture', 'listener-subscriber-through-interface', 'should not extend one of these classes: Symfony\Component\EventDispatcher\EventSubscriberInterface because listeners use Symfony\'s attributes');
    }

    public function testAListenerDeclaredWithAsEventListenerPassesTheArchitectureGate(): void
    {
        $this->assertAcceptedBy('architecture', 'listener-attribute');
    }
}
