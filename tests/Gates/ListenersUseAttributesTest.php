<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\Architecture\EveryClass;
use Intakt\Gates\Architecture\NotAnEventSubscriber;
use Intakt\Gates\Architecture\Rules\ListenersUseAttributes;
use Intakt\Gates\ArchitectureGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(ListenersUseAttributes::class)]
#[CoversClass(NotAnEventSubscriber::class)]
#[UsesClass(ArchitectureGate::class)]
#[UsesClass(EveryClass::class)]
final class ListenersUseAttributesTest extends SandboxTestCase
{
    private const string FINDING_START = 'listeners use Symfony\'s attributes';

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
        $this->assertRejectedBy('architecture', 'listener-subscriber-through-interface', 'should not extend Symfony\Component\EventDispatcher\EventSubscriberInterface because listeners use Symfony\'s attributes');
    }

    public function testTheKernelNamingEventSubscriberInterfaceInLowercaseFailsTheArchitectureGate(): void
    {
        $this->assertRejectedBy('architecture', 'listener-subscriber-in-lowercase', 'should not implement Symfony\Component\EventDispatcher\EventSubscriberInterface because '.self::FINDING_START);
    }

    public function testAListenerDeclaredWithAsEventListenerPassesTheArchitectureGate(): void
    {
        $this->assertAcceptedBy('architecture', 'listener-attribute');
    }
}
