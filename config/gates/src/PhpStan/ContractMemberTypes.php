<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PHPStan\BetterReflection\Reflection\Adapter\ReflectionClass;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionMethod;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionParameter;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\PhpDoc\Tag\ParamTag;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\Type;
use PHPStan\Type\TypehintHelper;

// what the members of one contract class are typed as; a member a trait brings is typed from the trait's own declaration, because PHPStan may read it without its PHPDoc, or read another abstract method than the one PHP keeps
/**
 * @phpstan-type Typed array{label: string, type: Type, documented: bool}
 */
final readonly class ContractMemberTypes
{
    /**
     * @var array<string, non-empty-list<TraitMethodOrigin>>
     */
    private array $brought;

    private TraitPhpDoc $traitDocs;

    public function __construct(public ClassReflection $class, private ContractBoundary $boundary, private FileTypeMapper $typeMapper)
    {
        $this->brought = TraitMethodVisibility::broughtTo($class->getNativeReflection());
        $this->traitDocs = new TraitPhpDoc($typeMapper);
    }

    // because the reflection leaves out an abstract method that insteadof excludes everywhere and PHP keeps
    /**
     * @return list<string>
     */
    public function methodsTraitsExpose(): array
    {
        $exposed = array_filter(array_merge([], ...array_values($this->brought)), fn (TraitMethodOrigin $origin): bool => $origin->isPublic() && $origin->user instanceof ReflectionClass && $this->boundary->isJudgedIn($this->class, $origin->user));

        return array_values(array_map(static fn (TraitMethodOrigin $origin): string => $origin->name, $exposed));
    }

    /**
     * @param list<string> $promoted
     *
     * @return list<array{string, Type}>
     */
    public function ofMethod(string $method, array $promoted): array
    {
        $name = sprintf('Method %s::%s()', $this->class->getDisplayName(), $method);
        $origins = $this->declarationsOf($method);
        $typed = array_merge([], ...array_map(fn (TraitMethodOrigin $origin): array => $this->typesOf($origin, $name), $origins));
        $skipped = array_map(static fn (string $parameter): string => sprintf('%s parameter $%s is typed', $name, $parameter), $promoted);
        $kept = array_filter($typed, fn (array $one): bool => !in_array($one['label'], $skipped, true) && ($one['documented'] || !$this->isReadFrom($origins, $method)));
        $replaced = $this->isReadElsewhere($origins, $method) ? [] : array_column(array_filter($kept, static fn (array $one): bool => $one['documented']), 'label');
        $read = $this->class->hasNativeMethod($method) && !$this->boundary->isOfVendorTrait($this->readMethod($method)) ? ContractSignatureTypes::of($method, $this->class, $promoted) : [];

        return [...array_values(array_map(static fn (array $one): array => [$one['label'], $one['type']], $kept)), ...array_values(array_filter($read, static fn (array $labeled): bool => !in_array($labeled[0], $replaced, true)))];
    }

    /**
     * @return array<string, Type>
     */
    public function paramTagsOf(ReflectionMethod $constructor): array
    {
        $declaring = $constructor->getBetterReflection()->getDeclaringClass();
        $origin = array_find($this->publicNamed($constructor->getName()), static fn (TraitMethodOrigin $origin): bool => $origin->isDeclarationOf($constructor));
        $comment = (string) $constructor->getDocComment();
        $doc = $origin instanceof TraitMethodOrigin ? $this->traitDocs->of($origin, $comment) : null;
        $doc ??= $this->typeMapper->getResolvedPhpDoc($declaring->getFileName(), $declaring->getName(), null, $constructor->getName(), $comment);

        return array_map(static fn (ParamTag $tag): Type => $tag->getType(), $doc->getParamTags());
    }

    // PHPStan reads an inherited property with the parent's own templates, so this class's arguments are put in place here
    public function ofProperty(string $name): Type
    {
        $property = $this->class->getNativeProperty($name);

        return ContractArrayTypes::specialized($this->broughtPropertyType($name) ?? $property->getReadableType(), $this->class, $property->getDeclaringClass()->getName());
    }

    // because a vendor's signature is not this project's to change; where the source does not settle which of several traits a name is from, one under src/ is enough to judge it
    public function isOfVendorTrait(string $method): bool
    {
        return [] === $this->declarationsOf($method) && ([] !== $this->publicNamed($method) || $this->boundary->isOfVendorTrait($this->readMethod($method)));
    }

    // because what PHP or a vendor package declares is not judged here
    /**
     * @return list<TraitMethodOrigin>
     */
    private function declarationsOf(string $method): array
    {
        return array_values(array_filter($this->publicNamed($method), fn (TraitMethodOrigin $origin): bool => $this->boundary->isOfThisProject($origin->declaringFile())));
    }

    /**
     * @return list<TraitMethodOrigin>
     */
    private function publicNamed(string $method): array
    {
        return array_values(array_filter($this->brought[strtolower($method)] ?? [], static fn (TraitMethodOrigin $origin): bool => $origin->isPublic()));
    }

    /**
     * @return list<Typed>
     */
    private function typesOf(TraitMethodOrigin $origin, string $method): array
    {
        $doc = $this->traitDocs->of($origin, (string) $origin->declaration->getDocComment());
        $returned = $doc?->getReturnTag()?->getType();
        $parameters = array_map(fn (ReflectionParameter $parameter): array => $this->parameterTypes($parameter, $doc, $method), $origin->declaration->getParameters());
        $result = ['label' => $method.' returns', 'type' => TypehintHelper::decideTypeFromReflection($origin->declaration->getReturnType(), $returned, $this->class), 'documented' => $returned instanceof Type];

        return array_map(fn (array $one): array => ['type' => ContractArrayTypes::specialized($one['type'], $this->class, $origin->user?->getName() ?? $this->class->getName())] + $one, [...array_merge([], ...$parameters), $result]);
    }

    /**
     * @return list<Typed>
     */
    private function parameterTypes(ReflectionParameter $parameter, ?ResolvedPhpDocBlock $doc, string $method): array
    {
        $name = $parameter->getName();
        $taken = ($doc?->getParamTags()[$name] ?? null)?->getType();
        $written = ($doc?->getParamOutTags()[$name] ?? null)?->getType();
        $types = [['label' => sprintf('%s parameter $%s is typed', $method, $name), 'type' => TypehintHelper::decideTypeFromReflection($parameter->getType(), $taken, $this->class, $parameter->isVariadic()), 'documented' => $taken instanceof Type]];

        return $written instanceof Type ? [...$types, ['label' => sprintf('%s parameter $%s is written as', $method, $name), 'type' => $written, 'documented' => true]] : $types;
    }

    /**
     * @param list<TraitMethodOrigin> $origins
     */
    private function isReadFrom(array $origins, string $method): bool
    {
        $read = $this->readMethod($method);

        return $read instanceof ReflectionMethod && array_all($origins, static fn (TraitMethodOrigin $origin): bool => $origin->isDeclarationOf($read));
    }

    // because a name the source does not settle, or that PHPStan reads from another method, must keep what PHPStan reads beside every declaration it may have; only of two abstract methods PHP may keep the other one
    /**
     * @param list<TraitMethodOrigin> $origins
     */
    private function isReadElsewhere(array $origins, string $method): bool
    {
        $read = $this->readMethod($method);

        return 1 !== count($origins) || ($read instanceof ReflectionMethod && !$this->isReadFrom($origins, $method) && (!$origins[0]->isAbstract() || !$read->isAbstract()));
    }

    private function readMethod(string $method): ?ReflectionMethod
    {
        $reflected = $this->class->getNativeReflection();

        return $reflected->hasMethod($method) ? $reflected->getMethod($method) : null;
    }

    // null for a property no trait promotes; the property's own @var counts before the constructor's @param, since PHPStan reads a promoted property that way
    private function broughtPropertyType(string $name): ?Type
    {
        $property = $this->class->getNativeReflection()->getProperty($name);
        $declaring = $property->getBetterReflection()->getDeclaringClass()->getName();
        $constructor = array_find(array_merge([], ...array_values($this->brought)), static fn (TraitMethodOrigin $origin): bool => $origin->declaringName() === $declaring && 0 === strcasecmp('__construct', $origin->documentedAs[0]));

        if (!$constructor instanceof TraitMethodOrigin) {
            return null;
        }

        $vars = $this->traitDocs->of($constructor, (string) $property->getDocComment())?->getVarTags() ?? [];
        $params = $this->traitDocs->of($constructor, (string) $constructor->declaration->getDocComment())?->getParamTags() ?? [];
        $tag = $vars[0] ?? $vars[$name] ?? $params[$name] ?? null;

        return null === $tag ? null : TypehintHelper::decideTypeFromReflection($property->getType(), $tag->getType(), $this->class);
    }
}
