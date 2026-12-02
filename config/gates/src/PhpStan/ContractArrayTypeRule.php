<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionMethod;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionParameter;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionProperty;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;

/**
 * @implements Rule<InClassNode>
 */
final readonly class ContractArrayTypeRule implements Rule
{
    private const string HOW_TO_COMPLY = ': a module contract takes and returns typed objects, never array shapes, arrays of scalars or untyped arrays; pass a readonly value object, or a list<Object> or array<string, Object> of objects or enums.';

    private ContractBoundary $boundary;

    public function __construct(string $root, private FileTypeMapper $typeMapper)
    {
        $this->boundary = new ContractBoundary($root);
    }

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        return $this->findingsIn($node->getClassReflection(), $node->getOriginalNode(), $scope->getFile());
    }

    // public because ContractTraitArrayTypeRule judges a trait under Contract/ by the same rules
    /**
     * @return list<IdentifierRuleError>
     */
    public function findingsIn(ClassReflection $class, ClassLike $declaration, string $file): array
    {
        if (!$this->boundary->isContract($file)) {
            return [];
        }

        $promoted = $this->promotedPublicNamesOf($class);
        $types = new ContractMemberTypes($class, $this->boundary, $this->typeMapper);
        $findings = [];

        $constructor = $class->getNativeReflection()->getConstructor();
        $promotedHere = $constructor instanceof ReflectionMethod ? $this->promotedParametersOf($constructor) : [];

        foreach ($this->exposedMethodsOf($types) as $method) {
            $skipped = $this->isConstructor($method) ? $promotedHere : [];
            $findings = [...$findings, ...$this->findingsOf($types->ofMethod($method, $skipped), $this->lineOf($method, $declaration))];
        }

        return [...$findings, ...$this->promotedInputFindings($types, $declaration, $promoted), ...$this->propertyFindings($types, $declaration, $promoted)];
    }

    // a promoted property a trait's constructor brings is the using class's own property, so it crosses the boundary as part of the class
    /**
     * @return list<string>
     */
    private function promotedPublicNamesOf(ClassReflection $class): array
    {
        $promoted = array_filter($class->getNativeReflection()->getProperties(ReflectionProperty::IS_PUBLIC), fn (ReflectionProperty $property): bool => $property->isPromoted() && !$this->boundary->isOfVendorTrait($property) && $this->boundary->isJudgedIn($class, $property->getDeclaringClass()));

        return array_values(array_map(static fn (ReflectionProperty $property): string => $property->getName(), $promoted));
    }

    // read from the constructor, not the class's properties, because a parameter that only shares its name with a property a parent promotes is an ordinary parameter
    /**
     * @return list<string>
     */
    private function promotedParametersOf(ReflectionMethod $constructor): array
    {
        $promoted = array_filter($constructor->getParameters(), static fn (ReflectionParameter $parameter): bool => $parameter->isPromoted());

        return array_values(array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $promoted));
    }

    // a public method a trait brings becomes the using class's own method, so it crosses the boundary as part of the class, and so does one a parent outside Contract/ declares
    /**
     * @return list<string>
     */
    private function exposedMethodsOf(ContractMemberTypes $types): array
    {
        $class = $types->class;
        $judged = array_filter($class->getNativeReflection()->getMethods(), fn (ReflectionMethod $method): bool => TraitMethodVisibility::isPublic($method) && $this->boundary->isJudgedIn($class, $method->getDeclaringClass()));
        $named = [];

        foreach ([...array_map(static fn (ReflectionMethod $method): string => $method->getName(), $judged), ...$types->methodsTraitsExpose()] as $method) {
            $named[strtolower($method)] ??= $method;
        }

        return array_values(array_filter($named, fn (string $method): bool => !$types->isOfVendorTrait($method) && !$this->isFixedByBuiltInInterface($method, $class)));
    }

    // not judged, because the built-in interface fixes the method's name and purpose (json_encode() calls JsonSerializable::jsonSerialize() whatever it returns)
    private function isFixedByBuiltInInterface(string $method, ClassReflection $class): bool
    {
        return array_any($class->getInterfaces(), static fn (ClassReflection $interface): bool => $interface->isBuiltin() && $interface->hasNativeMethod($method));
    }

    private function isConstructor(string $method): bool
    {
        return '__construct' === strtolower($method);
    }

    // a method a trait or a parent brings has no line in this class, so it is reported where the class starts
    private function lineOf(string $method, ClassLike $declaration): int
    {
        $declared = $declaration->getMethod($method);

        return $declared instanceof ClassMethod ? $declared->getStartLine() : $declaration->getStartLine();
    }

    /**
     * @param list<array{string, Type}> $typed
     *
     * @return list<IdentifierRuleError>
     */
    private function findingsOf(array $typed, int $line): array
    {
        $refused = array_filter($typed, static fn (array $labeled): bool => ContractArrayTypes::isRefused($labeled[1]));
        $described = array_unique(array_map(fn (array $labeled): string => $labeled[0].' '.$this->described($labeled[1]), $refused));

        return array_values(array_map(fn (string $what): IdentifierRuleError => $this->finding($what, $line), $described));
    }

    private function described(Type $type): string
    {
        return $type->describe(VerbosityLevel::precise());
    }

    private function finding(string $what, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message($what.self::HOW_TO_COMPLY)->identifier('intakt.contractArrayType')->line($line)->build();
    }

    // callers of a public constructor pass a promoted parameter in its @param shape, whatever the property keeps (@var) and whatever its visibility, so the property's type neither adds nor clears a finding; a private constructor is reached only through the class's own typed factories
    /**
     * @param list<string> $promoted
     *
     * @return list<IdentifierRuleError>
     */
    private function promotedInputFindings(ContractMemberTypes $types, ClassLike $declaration, array $promoted): array
    {
        $class = $types->class;
        $constructor = $class->getNativeReflection()->getConstructor();

        if (!$constructor instanceof ReflectionMethod || !TraitMethodVisibility::isPublic($constructor) || $types->isOfVendorTrait($constructor->getName()) || !$this->boundary->isJudgedIn($class, $constructor->getDeclaringClass())) {
            return [];
        }

        $tags = $types->paramTagsOf($constructor);
        $typed = $this->parameterTypesByName($class, $constructor->getName());
        $findings = [];

        foreach ($this->promotedParametersOf($constructor) as $name) {
            $input = ContractArrayTypes::specialized($tags[$name] ?? $typed[$name], $class, $constructor->getDeclaringClass()->getName());
            $reportedAsProperty = in_array($name, $promoted, true) && $input->equals($types->ofProperty($name));

            if (!$reportedAsProperty && ContractArrayTypes::isRefused($input)) {
                $findings[] = $this->finding(sprintf('Method %s::%s() parameter $%s is typed %s', $class->getDisplayName(), $constructor->getName(), $name, $this->described($input)), $this->lineOf($constructor->getName(), $declaration));
            }
        }

        return $findings;
    }

    // the fallback for a parameter without its own @param, because PHPStan then types a promoted parameter like its property
    /**
     * @return array<string, Type>
     */
    private function parameterTypesByName(ClassReflection $class, string $method): array
    {
        $typed = [];

        foreach ($class->getNativeMethod($method)->getVariants() as $variant) {
            foreach ($variant->getParameters() as $parameter) {
                $typed[$parameter->getName()] = $parameter->getType();
            }
        }

        return $typed;
    }

    /**
     * @param list<string> $promoted
     *
     * @return list<IdentifierRuleError>
     */
    private function propertyFindings(ContractMemberTypes $types, ClassLike $declaration, array $promoted): array
    {
        $lines = $this->promotedLinesOf($declaration);
        $findings = [];

        foreach ($promoted as $name) {
            $type = $types->ofProperty($name);

            if (ContractArrayTypes::isRefused($type)) {
                $findings[] = $this->finding(sprintf('Property %s::$%s is typed %s', $types->class->getDisplayName(), $name, $this->described($type)), $lines[$name] ?? $declaration->getStartLine());
            }
        }

        return $findings;
    }

    // a property a trait or a parent promotes has no line in this class, so it is reported where the class starts
    /**
     * @return array<string, int>
     */
    private function promotedLinesOf(ClassLike $declaration): array
    {
        $constructor = $declaration->getMethod('__construct');
        $lines = [];

        foreach ($constructor instanceof ClassMethod ? $constructor->params : [] as $param) {
            if ($param->isPromoted() && $param->var instanceof Variable && is_string($param->var->name)) {
                $lines[$param->var->name] = $param->getStartLine();
            }
        }

        return $lines;
    }
}
