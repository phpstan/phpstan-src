<?php declare(strict_types = 1);

namespace PHPStan\Type;

use Closure;
use PhpParser\Node\Name\FullyQualified;
use PHPStan\Analyser\OutOfClassScope;
use PHPStan\Node\InvalidateExprNode;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDoc\Tag\TemplateTag;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeParameterNode;
use PHPStan\PhpDocParser\Ast\Type\FullyQualifiedNameNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\Assertions;
use PHPStan\Reflection\Callables\CallableParametersAcceptor;
use PHPStan\Reflection\Callables\SimpleImpurePoint;
use PHPStan\Reflection\Callables\SimpleThrowPoint;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\Native\NativeParameterReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\PassedByReference;
use PHPStan\Reflection\Php\ClosureCallUnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Php\DummyParameter;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\Type\UnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedPropertyPrototypeReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\TemplateTypeVarianceMap;
use PHPStan\Type\Generic\UnresolvedTemplateArgumentType;
use PHPStan\Type\Traits\NonArrayTypeTrait;
use PHPStan\Type\Traits\NonGeneralizableTypeTrait;
use PHPStan\Type\Traits\NonIterableTypeTrait;
use PHPStan\Type\Traits\NonOffsetAccessibleTypeTrait;
use PHPStan\Type\Traits\NonRemoveableTypeTrait;
use PHPStan\Type\Traits\OperatorTypeTrait;
use PHPStan\Type\Traits\UndecidedComparisonTypeTrait;
use function array_key_exists;
use function array_map;
use function array_merge;
use function count;
use function in_array;

/** @api */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ClosureType.cpp')]
class ClosureType implements TypeWithClassName, CallableParametersAcceptor
{

	use NonArrayTypeTrait;
	use NonIterableTypeTrait;
	use UndecidedComparisonTypeTrait;
	use NonOffsetAccessibleTypeTrait;
	use NonRemoveableTypeTrait;
	use NonGeneralizableTypeTrait;
	use OperatorTypeTrait;

	/** @var list<ParameterReflection> */
	private array $parameters;

	private Type $returnType;

	private bool $isCommonCallable;

	private ObjectType $objectType;

	private TemplateTypeMap $templateTypeMap;

	private TemplateTypeMap $resolvedTemplateTypeMap;

	private TemplateTypeVarianceMap $callSiteVarianceMap;

	/** @var SimpleImpurePoint[] */
	private array $impurePoints;

	private TrinaryLogic $acceptsNamedArguments;

	private TrinaryLogic $mustUseReturnValue;

	private Assertions $assertions;

	private TrinaryLogic $isStatic;

	/** @var array<int, string> */
	private array $cachedDescriptions = [];

	private ?bool $hasUnresolvedTemplateArgumentType = null;

	/**
	 * @api
	 * @param list<ParameterReflection>|null $parameters
	 * @param array<non-empty-string, TemplateTag> $templateTags
	 * @param SimpleThrowPoint[] $throwPoints
	 * @param ?SimpleImpurePoint[] $impurePoints
	 * @param InvalidateExprNode[] $invalidateExpressions
	 * @param string[] $usedVariables
	 * @param array<string, Type> $byRefUseTypes per by-ref use of a closure whose effects apply where it is invoked, the marker of its site (see ClosureSignatureInference); for a closure whose invocations are not analysed, the type an invocation leaves the variable with, which a call widens it to
	 * @param ClosureOrigin|null $origin the callee of a first-class callable or a partial function application, whose call a call of the closure replays
	 * @param UnresolvedTemplateArgumentType|null $thisMarker the marker of the object a closure written where nothing types it gets as `$this` where it is bound (see ClosureSignatureInference)
	 */
	public function __construct(
		?array $parameters = null,
		?Type $returnType = null,
		private bool $variadic = true,
		?TemplateTypeMap $templateTypeMap = null,
		?TemplateTypeMap $resolvedTemplateTypeMap = null,
		?TemplateTypeVarianceMap $callSiteVarianceMap = null,
		private array $templateTags = [],
		private array $throwPoints = [],
		?array $impurePoints = null,
		private array $invalidateExpressions = [],
		private array $usedVariables = [],
		?TrinaryLogic $acceptsNamedArguments = null,
		?TrinaryLogic $mustUseReturnValue = null,
		?Assertions $assertions = null,
		?TrinaryLogic $isStatic = null,
		private array $byRefUseTypes = [],
		private ?ClosureOrigin $origin = null,
		private ?UnresolvedTemplateArgumentType $thisMarker = null,
	)
	{
		if ($acceptsNamedArguments === null) {
			$acceptsNamedArguments = TrinaryLogic::createYes();
		}
		$this->acceptsNamedArguments = $acceptsNamedArguments;
		if ($mustUseReturnValue === null) {
			$mustUseReturnValue = TrinaryLogic::createMaybe();
		}
		$this->mustUseReturnValue = $mustUseReturnValue;

		$this->parameters = $parameters ?? [];
		$this->returnType = $returnType ?? new MixedType();
		$this->isCommonCallable = $parameters === null && $returnType === null;
		$this->objectType = new ObjectType(Closure::class);
		$this->templateTypeMap = $templateTypeMap ?? TemplateTypeMap::createEmpty();
		$this->resolvedTemplateTypeMap = $resolvedTemplateTypeMap ?? TemplateTypeMap::createEmpty();
		$this->callSiteVarianceMap = $callSiteVarianceMap ?? TemplateTypeVarianceMap::createEmpty();
		$this->impurePoints = $impurePoints ?? [new SimpleImpurePoint('functionCall', 'call to an unknown Closure', false)];
		$this->assertions = $assertions ?? Assertions::createEmpty();
		$this->isStatic = $isStatic ?? TrinaryLogic::createMaybe();
	}

	public function getAsserts(): Assertions
	{
		return $this->assertions;
	}

	/**
	 * @return array<non-empty-string, TemplateTag>
	 */
	public function getTemplateTags(): array
	{
		return $this->templateTags;
	}

	public static function createPure(): self
	{
		return new self(
			parameters: null,
			returnType: null,
			variadic: true,
			templateTypeMap: null,
			resolvedTemplateTypeMap: null,
			callSiteVarianceMap: null,
			templateTags: [],
			throwPoints: [],
			impurePoints: [],
		);
	}

	public function isPure(): TrinaryLogic
	{
		$impurePoints = $this->getImpurePoints();
		if (count($impurePoints) === 0) {
			return TrinaryLogic::createYes();
		}

		$certainCount = 0;
		foreach ($impurePoints as $impurePoint) {
			if (!$impurePoint->isCertain()) {
				continue;
			}

			$certainCount++;
		}

		return $certainCount > 0 ? TrinaryLogic::createNo() : TrinaryLogic::createMaybe();
	}

	public function getClassName(): string
	{
		return $this->objectType->getClassName();
	}

	public function getClassReflection(): ?ClassReflection
	{
		return $this->objectType->getClassReflection();
	}

	public function getAncestorWithClassName(string $className): ?TypeWithClassName
	{
		return $this->objectType->getAncestorWithClassName($className);
	}

	public function getReferencedClasses(): array
	{
		$classes = $this->objectType->getReferencedClasses();
		foreach ($this->parameters as $parameter) {
			$classes = array_merge($classes, $parameter->getType()->getReferencedClasses());
		}
		foreach ($this->assertions->getAll() as $assertTag) {
			$classes = array_merge($classes, $assertTag->getType()->getReferencedClasses());
		}

		return array_merge($classes, $this->returnType->getReferencedClasses());
	}

	public function getObjectClassNames(): array
	{
		return $this->objectType->getObjectClassNames();
	}

	public function getObjectClassReflections(): array
	{
		return $this->objectType->getObjectClassReflections();
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		if ($type instanceof CompoundType) {
			return $type->isAcceptedBy($this, $strictTypes);
		}

		if (!$type instanceof ClosureType) {
			return $this->objectType->accepts($type, $strictTypes);
		}

		return $this->isSuperTypeOfInternal($type, true, $strictTypes)->toAcceptsResult();
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		if ($type instanceof CompoundType) {
			return $type->isSubTypeOf($this);
		}

		return $this->isSuperTypeOfInternal($type, false);
	}

	private function isSuperTypeOfInternal(Type $type, bool $treatMixedAsAny, bool $strictTypes = true): IsSuperTypeOfResult
	{
		if ($type instanceof self) {
			$parameterTypes = array_map(static fn ($parameter) => $parameter->getType(), $this->getParameters());
			$variant = ParametersAcceptorSelector::selectFromTypes($parameterTypes, [$type], false);
			if (!$variant instanceof CallableParametersAcceptor) {
				return IsSuperTypeOfResult::createNo([]);
			}
			$result = CallableTypeHelper::isParametersAcceptorSuperTypeOf(
				$this,
				$variant,
				$treatMixedAsAny,
				$strictTypes,
			);
			if (!$treatMixedAsAny && $this->origin !== null && !self::hasEqualOrigins($this, $type)) {
				// a closure created from another callee, or from an unknown one,
				// is not known to be created from this one
				return $result->and(IsSuperTypeOfResult::createMaybe());
			}

			return $result;
		}

		if ($type->getObjectClassNames() === [Closure::class]) {
			return IsSuperTypeOfResult::createMaybe();
		}

		return $this->objectType->isSuperTypeOf($type);
	}

	public function equals(Type $type): bool
	{
		if (!$type instanceof self) {
			return false;
		}

		return $this->describe(VerbosityLevel::precise()) === $type->describe(VerbosityLevel::precise())
			&& $this->isPure()->equals($type->isPure())
			&& $this->isStatic->equals($type->isStatic)
			&& $this->hasEqualUnresolvedSignature($type)
			&& self::hasEqualOrigins($this, $type);
	}

	private static function hasEqualOrigins(self $a, self $b): bool
	{
		if ($a->origin === null || $b->origin === null) {
			return $a->origin === $b->origin;
		}

		return $a->origin->equals($b->origin);
	}

	/**
	 * An unresolved template argument describes as its delegate, but a closure
	 * whose signature is still being inferred (see ClosureSignatureInference),
	 * or that returns an object whose template arguments are, is not the same
	 * closure as one with the delegate types.
	 */
	private function hasEqualUnresolvedSignature(self $other): bool
	{
		$pairs = [[$this->returnType, $other->returnType]];
		foreach ($this->parameters as $i => $parameter) {
			if (!isset($other->parameters[$i])) {
				continue;
			}
			$pairs[] = [$parameter->getType(), $other->parameters[$i]->getType()];
		}
		foreach ($pairs as [$ours, $theirs]) {
			// the same type: skips the walk of a signature that grows with
			// each invocation (see closure-variable-invocations.php)
			if ($ours === $theirs) {
				continue;
			}
			if (!$ours->hasUnresolvedTemplateArgumentType() && !$theirs->hasUnresolvedTemplateArgumentType()) {
				continue;
			}
			if (!$ours->equals($theirs)) {
				return false;
			}
		}
		if (count($this->byRefUseTypes) !== count($other->byRefUseTypes)) {
			return false;
		}
		foreach ($this->byRefUseTypes as $name => $type) {
			if (!isset($other->byRefUseTypes[$name]) || !$type->equals($other->byRefUseTypes[$name])) {
				return false;
			}
		}
		if ($this->thisMarker === null || $other->thisMarker === null) {
			return $this->thisMarker === $other->thisMarker;
		}

		return $this->thisMarker->equals($other->thisMarker);
	}

	public function describe(VerbosityLevel $level): string
	{
		return $this->cachedDescriptions[$level->getLevelValue()] ??= $level->handle(
			static fn (): string => 'Closure',
			function (): string {
				if ($this->isCommonCallable) {
					$prefix = $this->isStatic->yes() ? 'static-' : '';
					$name = $this->isPure()->yes() ? 'pure-Closure' : 'Closure';
					return $prefix . $name;
				}

				return $this->describeCallable();
			},
			function (): string {
				$prefix = $this->isStatic->yes() ? 'static-' : '';

				if ($this->isCommonCallable) {
					$name = $this->isPure()->yes() ? 'pure-Closure' : 'Closure';
					return $prefix . $name;
				}

				return $prefix . $this->describeCallable();
			},
			function (): string {
				$description = $this->describe(VerbosityLevel::precise());
				if ($this->origin === null) {
					return $description;
				}

				return $description . ' from ' . $this->origin->describe();
			},
		);
	}

	private function describeCallable(): string
	{
		$assertedParameterNames = [];
		foreach ($this->assertions->getAll() as $assertTag) {
			$assertedParameterNames[$assertTag->getParameter()->getParameterName()] = true;
		}
		$selfWithoutParameterNames = new self(
			array_map(static fn (ParameterReflection $p): ParameterReflection => new DummyParameter(
				array_key_exists('$' . $p->getName(), $assertedParameterNames) ? $p->getName() : '',
				$p->getType(),
				optional: $p->isOptional() && !$p->isVariadic(),
				passedByReference: PassedByReference::createNo(),
				variadic: $p->isVariadic(),
				defaultValue: $p->getDefaultValue(),
			), $this->parameters),
			$this->returnType,
			$this->variadic,
			$this->templateTypeMap,
			$this->resolvedTemplateTypeMap,
			$this->callSiteVarianceMap,
			$this->templateTags,
			$this->throwPoints,
			$this->impurePoints,
			$this->invalidateExpressions,
			$this->usedVariables,
			$this->acceptsNamedArguments,
			$this->mustUseReturnValue,
			$this->assertions,
			$this->isStatic,
		);

		return TypeNodeDescriber::describe($selfWithoutParameterNames->toPhpDocNode());
	}

	public function isOffsetAccessLegal(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isObject(): TrinaryLogic
	{
		return $this->objectType->isObject();
	}

	public function getClassStringType(): Type
	{
		return $this->objectType->getClassStringType();
	}

	public function isEnum(): TrinaryLogic
	{
		return $this->objectType->isEnum();
	}

	public function getTemplateType(string $ancestorClassName, string $templateTypeName): Type
	{
		return $this->objectType->getTemplateType($ancestorClassName, $templateTypeName);
	}

	public function canAccessProperties(): TrinaryLogic
	{
		return $this->objectType->canAccessProperties();
	}

	public function hasProperty(string $propertyName): TrinaryLogic
	{
		return $this->objectType->hasProperty($propertyName);
	}

	public function getProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->objectType->getProperty($propertyName, $scope);
	}

	public function getUnresolvedPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		return $this->objectType->getUnresolvedPropertyPrototype($propertyName, $scope);
	}

	public function hasInstanceProperty(string $propertyName): TrinaryLogic
	{
		return $this->objectType->hasInstanceProperty($propertyName);
	}

	public function getInstanceProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->objectType->getInstanceProperty($propertyName, $scope);
	}

	public function getUnresolvedInstancePropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		return $this->objectType->getUnresolvedInstancePropertyPrototype($propertyName, $scope);
	}

	public function hasStaticProperty(string $propertyName): TrinaryLogic
	{
		return $this->objectType->hasStaticProperty($propertyName);
	}

	public function getStaticProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->objectType->getStaticProperty($propertyName, $scope);
	}

	public function getUnresolvedStaticPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		return $this->objectType->getUnresolvedStaticPropertyPrototype($propertyName, $scope);
	}

	public function canCallMethods(): TrinaryLogic
	{
		return $this->objectType->canCallMethods();
	}

	public function hasMethod(string $methodName): TrinaryLogic
	{
		return $this->objectType->hasMethod($methodName);
	}

	public function getMethod(string $methodName, ClassMemberAccessAnswerer $scope): ExtendedMethodReflection
	{
		return $this->getUnresolvedMethodPrototype($methodName, $scope)->getTransformedMethod();
	}

	public function getUnresolvedMethodPrototype(string $methodName, ClassMemberAccessAnswerer $scope): UnresolvedMethodPrototypeReflection
	{
		if (in_array($methodName, ['call', '__invoke'], true)) {
			return new ClosureCallUnresolvedMethodPrototypeReflection(
				$this->objectType->getUnresolvedMethodPrototype($methodName, $scope),
				$this,
				$methodName === 'call',
			);
		}

		return $this->objectType->getUnresolvedMethodPrototype($methodName, $scope);
	}

	public function canAccessConstants(): TrinaryLogic
	{
		return $this->objectType->canAccessConstants();
	}

	public function hasConstant(string $constantName): TrinaryLogic
	{
		return $this->objectType->hasConstant($constantName);
	}

	public function getConstant(string $constantName): ClassConstantReflection
	{
		return $this->objectType->getConstant($constantName);
	}

	public function getConstantStrings(): array
	{
		return [];
	}

	public function isIterable(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isIterableAtLeastOnce(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isCallable(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function getEnumCases(): array
	{
		return [];
	}

	public function getEnumCaseObject(): ?EnumCaseObjectType
	{
		return null;
	}

	public function isCommonCallable(): bool
	{
		return $this->isCommonCallable;
	}

	public function getCallableParametersAcceptors(ClassMemberAccessAnswerer $scope): array
	{
		return [$this];
	}

	public function getThrowPoints(): array
	{
		return $this->throwPoints;
	}

	public function getImpurePoints(): array
	{
		return $this->impurePoints;
	}

	public function getInvalidateExpressions(): array
	{
		return $this->invalidateExpressions;
	}

	public function getUsedVariables(): array
	{
		return $this->usedVariables;
	}

	/** @return array<string, Type> */
	public function getByRefUseTypes(): array
	{
		return $this->byRefUseTypes;
	}

	public function getOrigin(): ?ClosureOrigin
	{
		return $this->origin;
	}

	public function getThisMarker(): ?UnresolvedTemplateArgumentType
	{
		return $this->thisMarker;
	}

	/**
	 * Memoized: every invocation of a closure asks while its signature is
	 * still being inferred (see ClosureSignatureInference), and a signature
	 * inferred from the invocations is as large as they are many.
	 */
	public function hasUnresolvedTemplateArgumentType(): bool
	{
		if ($this->hasUnresolvedTemplateArgumentType !== null) {
			return $this->hasUnresolvedTemplateArgumentType;
		}

		$contains = false;
		TypeTraverser::map($this, static function (Type $type, callable $traverse) use (&$contains): Type {
			if ($type instanceof UnresolvedTemplateArgumentType) {
				$contains = true;
			}

			return $contains ? $type : $traverse($type);
		});

		return $this->hasUnresolvedTemplateArgumentType = $contains;
	}

	/**
	 * @internal
	 * @deprecated Use hasUnresolvedTemplateArgumentType()
	 */
	public function containsUnresolvedTemplateArgument(): bool
	{
		return $this->hasUnresolvedTemplateArgumentType();
	}

	public function acceptsNamedArguments(): TrinaryLogic
	{
		return $this->acceptsNamedArguments;
	}

	public function mustUseReturnValue(): TrinaryLogic
	{
		return $this->mustUseReturnValue;
	}

	public function isStaticClosure(): TrinaryLogic
	{
		return $this->isStatic;
	}

	public function isCloneable(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function toBoolean(): BooleanType
	{
		return new ConstantBooleanType(true);
	}

	public function toNumber(): Type
	{
		return new ErrorType();
	}

	public function toBitwiseNotType(): Type
	{
		return new ErrorType();
	}

	public function toGetClassResultType(): Type
	{
		return $this->getClassStringType();
	}

	public function toClassConstantType(ReflectionProvider $reflectionProvider): Type
	{
		return $this->objectType->toClassConstantType($reflectionProvider);
	}

	public function toObjectTypeForInstanceofCheck(): ClassNameToObjectTypeResult
	{
		return new ClassNameToObjectTypeResult($this, true);
	}

	public function toObjectTypeForIsACheck(Type $objectOrClassType, bool $allowString, bool $allowSameClass): ClassNameToObjectTypeResult
	{
		if ($allowString) {
			return new ClassNameToObjectTypeResult(
				new UnionType([new ObjectWithoutClassType(), new ClassStringType()]),
				false,
			);
		}

		return new ClassNameToObjectTypeResult(new ObjectWithoutClassType(), false);
	}

	public function toAbsoluteNumber(): Type
	{
		return new ErrorType();
	}

	public function toInteger(): Type
	{
		return new ErrorType();
	}

	public function toFloat(): Type
	{
		return new ErrorType();
	}

	public function toString(): Type
	{
		return new ErrorType();
	}

	public function toArray(): Type
	{
		return new ConstantArrayType(
			[new ConstantIntegerType(0)],
			[$this],
			[1],
			isList: TrinaryLogic::createYes(),
		);
	}

	public function toArrayKey(): Type
	{
		return new ErrorType();
	}

	public function toCoercedArgumentType(bool $strictTypes): Type
	{
		return TypeCombinator::union($this, new CallableType());
	}

	public function getTemplateTypeMap(): TemplateTypeMap
	{
		return $this->templateTypeMap;
	}

	public function getResolvedTemplateTypeMap(): TemplateTypeMap
	{
		return $this->resolvedTemplateTypeMap;
	}

	public function getCallSiteVarianceMap(): TemplateTypeVarianceMap
	{
		return $this->callSiteVarianceMap;
	}

	/**
	 * @return list<ParameterReflection>
	 */
	public function getParameters(): array
	{
		return $this->parameters;
	}

	public function isVariadic(): bool
	{
		return $this->variadic;
	}

	public function getReturnType(): Type
	{
		return $this->returnType;
	}

	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
	{
		if ($receivedType instanceof UnionType || $receivedType instanceof IntersectionType) {
			return $receivedType->inferTemplateTypesOn($this);
		}

		if ($receivedType->isCallable()->no() || ! $receivedType instanceof self) {
			return TemplateTypeMap::createEmpty();
		}

		$parametersAcceptors = $receivedType->getCallableParametersAcceptors(new OutOfClassScope());

		$typeMap = TemplateTypeMap::createEmpty();

		foreach ($parametersAcceptors as $parametersAcceptor) {
			$typeMap = $typeMap->union($this->inferTemplateTypesOnParametersAcceptor($parametersAcceptor));
		}

		return $typeMap;
	}

	private function inferTemplateTypesOnParametersAcceptor(ParametersAcceptor $parametersAcceptor): TemplateTypeMap
	{
		$parameterTypes = array_map(static fn ($parameter) => $parameter->getType(), $this->getParameters());
		$parametersAcceptor = ParametersAcceptorSelector::selectFromTypes($parameterTypes, [$parametersAcceptor], false);
		$args = $parametersAcceptor->getParameters();
		$returnType = $parametersAcceptor->getReturnType();

		$typeMap = TemplateTypeMap::createEmpty();
		foreach ($this->getParameters() as $i => $param) {
			$paramType = $param->getType();
			if (isset($args[$i])) {
				$argType = $args[$i]->getType();
			} elseif ($paramType instanceof TemplateType) {
				$argType = TemplateTypeHelper::resolveToBounds($paramType);
			} else {
				$argType = new NeverType();
			}

			$typeMap = $typeMap->union($paramType->inferTemplateTypes($argType)->swapBounds());
		}

		$typeMap = $typeMap->union(CallableAssertionsHelper::inferTemplateTypesOnAsserts($this, $parametersAcceptor));

		return CallableTypeHelper::inferReturnTemplateTypes($this->getReturnType(), $returnType, $typeMap);
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		$references = $this->getReturnType()->getReferencedTemplateTypes(
			$positionVariance->compose(TemplateTypeVariance::createCovariant()),
		);

		foreach ($this->assertions->getAll() as $assertTag) {
			foreach ($assertTag->getType()->getReferencedTemplateTypes($positionVariance->compose(TemplateTypeVariance::createCovariant())) as $reference) {
				$references[] = $reference;
			}
		}

		$paramVariance = $positionVariance->compose(TemplateTypeVariance::createContravariant());

		foreach ($this->getParameters() as $param) {
			foreach ($param->getType()->getReferencedTemplateTypes($paramVariance) as $reference) {
				$references[] = $reference;
			}
		}

		return $references;
	}

	public function traverse(callable $cb): Type
	{
		if ($this->isCommonCallable) {
			return $this;
		}

		$changed = false;
		$mapped = static function (Type $type) use ($cb, &$changed): Type {
			$newType = $cb($type);
			if ($newType !== $type) {
				$changed = true;
			}

			return $newType;
		};

		$traversed = new self(
			array_map(static function (ParameterReflection $param) use ($mapped): NativeParameterReflection {
				$defaultValue = $param->getDefaultValue();
				return new NativeParameterReflection(
					$param->getName(),
					$param->isOptional(),
					$mapped($param->getType()),
					$param->passedByReference(),
					$param->isVariadic(),
					$defaultValue !== null ? $mapped($defaultValue) : null,
				);
			}, $this->getParameters()),
			$mapped($this->getReturnType()),
			$this->isVariadic(),
			$this->templateTypeMap,
			$this->resolvedTemplateTypeMap,
			$this->callSiteVarianceMap,
			$this->templateTags,
			$this->throwPoints,
			$this->impurePoints,
			$this->invalidateExpressions,
			$this->usedVariables,
			$this->acceptsNamedArguments,
			$this->mustUseReturnValue,
			$this->assertions->mapTypes($mapped),
			$this->isStatic,
			$this->byRefUseTypes,
			$this->origin?->traverse($mapped),
			$this->thisMarker,
		);

		// an unchanged callable keeps its identity, like the unions holding it
		return $changed ? $traversed : $this;
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		if ($this->isCommonCallable) {
			return $this;
		}

		if (!$right instanceof self) {
			return $this;
		}

		$rightParameters = $right->getParameters();
		if (count($this->getParameters()) !== count($rightParameters)) {
			return $this;
		}

		$parameters = [];
		foreach ($this->getParameters() as $i => $leftParam) {
			$rightParam = $rightParameters[$i];
			$leftDefaultValue = $leftParam->getDefaultValue();
			$rightDefaultValue = $rightParam->getDefaultValue();
			$defaultValue = $leftDefaultValue;
			if ($leftDefaultValue !== null && $rightDefaultValue !== null) {
				$defaultValue = $cb($leftDefaultValue, $rightDefaultValue);
			}
			$parameters[] = new NativeParameterReflection(
				$leftParam->getName(),
				$leftParam->isOptional(),
				$cb($leftParam->getType(), $rightParam->getType()),
				$leftParam->passedByReference(),
				$leftParam->isVariadic(),
				$defaultValue,
			);
		}

		return new self(
			$parameters,
			$cb($this->getReturnType(), $right->getReturnType()),
			$this->isVariadic(),
			$this->templateTypeMap,
			$this->resolvedTemplateTypeMap,
			$this->callSiteVarianceMap,
			$this->templateTags,
			$this->throwPoints,
			$this->impurePoints,
			$this->invalidateExpressions,
			$this->usedVariables,
			$this->acceptsNamedArguments,
			$this->mustUseReturnValue,
			$this->assertions,
			$this->isStatic,
			$this->byRefUseTypes,
			$this->origin,
			$this->thisMarker,
		);
	}

	public function getKindMask(): int
	{
		return TypeKind::OBJECT;
	}

	public function isNull(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isConstantValue(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isConstantScalarValue(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function getConstantScalarTypes(): array
	{
		return [];
	}

	public function getConstantScalarValues(): array
	{
		return [];
	}

	public function isTrue(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isFalse(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isBoolean(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isFloat(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isInteger(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isString(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isNumericString(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isDecimalIntegerString(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isNonEmptyString(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isNonFalsyString(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isLiteralString(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function getStringRefinement(): ?int
	{
		return null;
	}

	public function isLowercaseString(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isClassString(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isUppercaseString(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function getClassStringObjectType(): Type
	{
		return new ErrorType();
	}

	public function getObjectTypeOrClassStringObjectType(): Type
	{
		return $this;
	}

	public function isVoid(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isScalar(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		return new BooleanType();
	}

	public function arithmeticPower(Type $exponent, PhpVersion $phpVersion): Type
	{
		return new ErrorType();
	}

	public function getFiniteTypes(): array
	{
		return [];
	}

	public function toPhpDocNode(): TypeNode
	{
		if ($this->isCommonCallable) {
			$prefix = $this->isStatic->yes() ? 'static-' : '';
			if ($prefix === '' && !$this->isPure()->yes()) {
				return new FullyQualifiedNameNode(Closure::class);
			}

			$name = $this->isPure()->yes() ? 'pure-Closure' : 'Closure';
			return new IdentifierTypeNode($prefix . $name);
		}

		$parameters = [];
		foreach ($this->parameters as $parameter) {
			$parameters[] = new CallableTypeParameterNode(
				$parameter->getType()->toPhpDocNode(),
				!$parameter->passedByReference()->no(),
				$parameter->isVariadic(),
				$parameter->getName() === '' ? '' : '$' . $parameter->getName(),
				$parameter->isOptional(),
			);
		}

		$templateTags = [];
		foreach ($this->templateTags as $templateName => $templateTag) {
			$templateTags[] = new TemplateTagValueNode(
				$templateName,
				$templateTag->getBound()->toPhpDocNode(),
				'',
			);
		}

		$returnTypeNode = CallableAssertionsHelper::toConditionalReturnTypeNode($this->assertions, $this->parameters, $this->returnType)
			?? $this->returnType->toPhpDocNode();

		return new CallableTypeNode(
			new FullyQualifiedNameNode(Closure::class),
			$parameters,
			$returnTypeNode,
			$templateTags,
		);
	}

	public function toNativePhpTypeNode(NativeTypePosition $position)
	{
		return $position->isClassNameAllowed() ? new FullyQualified('Closure') : null;
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		foreach ($this->parameters as $parameter) {
			if ($parameter->getType()->hasTemplateOrLateResolvableType()) {
				return true;
			}

			if (!$parameter instanceof ExtendedParameterReflection) {
				continue;
			}

			if ($parameter->getOutType() !== null && $parameter->getOutType()->hasTemplateOrLateResolvableType()) {
				return true;
			}
			if ($parameter->getClosureThisType() !== null && $parameter->getClosureThisType()->hasTemplateOrLateResolvableType()) {
				return true;
			}
		}

		foreach ($this->assertions->getAll() as $assertTag) {
			if ($assertTag->getType()->hasTemplateOrLateResolvableType()) {
				return true;
			}
		}

		return $this->getReturnType()->hasTemplateOrLateResolvableType();
	}

	public function toValueSet(): ValueSet
	{
		return ValueSet::createObjects($this);
	}

	public function tryUnion(Type $otherType): ?Type
	{
		return null;
	}

	public function tryIntersect(Type $otherType): ?Type
	{
		return null;
	}

}
