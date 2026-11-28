<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\Type\UnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedPropertyPrototypeReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\BooleanType;
use PHPStan\Type\ClassNameToObjectTypeResult;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\MixedType;
use PHPStan\Type\NativeTypePosition;
use PHPStan\Type\NumberSet;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\ValueSet;
use PHPStan\Type\VerbosityLevel;
use function sprintf;

/**
 * A template referenced inside its own bound, directly or through other templates
 * of the same declaration, like the inner T in `@template T of Comparable<T>`.
 *
 * It is the same type variable as the template it refers to, which it looks up from
 * its TemplateSelfReferenceTarget only when asked, because the template does not
 * exist yet while its bound is being resolved. describe(), equals(), traverse() and
 * the other methods that walk a type's structure stop here instead of following the
 * bound, which would lead back to this reference.
 */
#[ReferencedByTurboExtension(key: 'templateSelfReferenceType')]
final class TemplateSelfReferenceType implements TemplateType
{

	private ?Type $bound = null;

	private bool $delegating = false;

	/**
	 * @param non-empty-string $name
	 */
	public function __construct(
		private TemplateSelfReferenceTarget $target,
		private TemplateTypeScope $scope,
		private string $name,
		private TemplateTypeVariance $variance,
		private TemplateTypeStrategy $strategy,
	)
	{
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function getScope(): TemplateTypeScope
	{
		return $this->scope;
	}

	/**
	 * The template's bound with the references to templates of its declaration in it,
	 * this one included, left out, so that code following bounds ends.
	 */
	public function getBound(): Type
	{
		if ($this->bound !== null) {
			return $this->bound;
		}

		$template = $this->findTemplate();
		if ($template === null) {
			return new MixedType();
		}

		return $this->bound = TypeTraverser::map(
			$template->getBound(),
			static fn (Type $type, callable $traverse): Type => $type instanceof self ? new MixedType() : $traverse($type),
		);
	}

	public function getDefault(): ?Type
	{
		return $this->findTemplate()?->getDefault();
	}

	public function isArgument(): bool
	{
		return $this->strategy->isArgument();
	}

	public function toArgument(): TemplateType
	{
		return $this->target->getArgumentReference();
	}

	public function getVariance(): TemplateTypeVariance
	{
		return $this->variance;
	}

	public function getStrategy(): TemplateTypeStrategy
	{
		return $this->strategy;
	}

	public function describe(VerbosityLevel $level): string
	{
		return $level->handle(
			fn (): string => $this->name,
			fn (): string => $this->name,
			fn (): string => sprintf('%s (%s, %s)', $this->name, $this->scope->describe(), $this->isArgument() ? 'argument' : 'parameter'),
		);
	}

	public function equals(Type $type): bool
	{
		return $type instanceof self
			&& $this->refersToSameTemplate($type)
			&& $type->isArgument() === $this->isArgument();
	}

	public function traverse(callable $cb): Type
	{
		return $this;
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		return $this;
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		return [new TemplateTypeReference($this, $positionVariance)];
	}

	public function getReferencedClasses(): array
	{
		return [];
	}

	public function toPhpDocNode(): TypeNode
	{
		return new IdentifierTypeNode($this->name);
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		return true;
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		return false;
	}

	public function generalize(GeneralizePrecision $precision): Type
	{
		return $this;
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		if ($this->refersToSameTemplate($type)) {
			return IsSuperTypeOfResult::createYes();
		}

		return $this->delegate(static fn (Type $template) => $template->isSuperTypeOf($type));
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		if ($this->refersToSameTemplate($otherType)) {
			return IsSuperTypeOfResult::createYes();
		}

		return $this->delegate(static fn (TemplateType $template) => $template->isSubTypeOf($otherType));
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		if ($this->refersToSameTemplate($type)) {
			return AcceptsResult::createYes();
		}

		return $this->delegate(static fn (Type $template) => $template->accepts($type, $strictTypes));
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		if ($this->refersToSameTemplate($acceptingType)) {
			return AcceptsResult::createYes();
		}

		return $this->delegate(static fn (TemplateType $template) => $template->isAcceptedBy($acceptingType, $strictTypes));
	}

	/**
	 * Infers like an unbounded template: inferring through the bound would come back here.
	 */
	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
	{
		return $this->getUnboundedTemplate()->inferTemplateTypes($receivedType);
	}

	public function arithmeticAdd(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->arithmeticAdd($right, $phpVersion));
	}

	public function arithmeticDivide(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->arithmeticDivide($right, $phpVersion));
	}

	public function arithmeticIntDivide(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->arithmeticIntDivide($right, $phpVersion));
	}

	public function arithmeticModulo(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->arithmeticModulo($right, $phpVersion));
	}

	public function arithmeticMultiply(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->arithmeticMultiply($right, $phpVersion));
	}

	public function arithmeticNegate(PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->arithmeticNegate($phpVersion));
	}

	public function arithmeticPower(Type $exponent, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->arithmeticPower($exponent, $phpVersion));
	}

	public function arithmeticSubtract(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->arithmeticSubtract($right, $phpVersion));
	}

	public function arrayUnion(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->arrayUnion($right, $phpVersion));
	}

	public function bitwiseAnd(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->bitwiseAnd($right, $phpVersion));
	}

	public function bitwiseOr(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->bitwiseOr($right, $phpVersion));
	}

	public function bitwiseShiftLeft(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->bitwiseShiftLeft($right, $phpVersion));
	}

	public function bitwiseShiftRight(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->bitwiseShiftRight($right, $phpVersion));
	}

	public function bitwiseXor(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->bitwiseXor($right, $phpVersion));
	}

	public function canAccessConstants(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->canAccessConstants());
	}

	public function canAccessProperties(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->canAccessProperties());
	}

	public function canCallMethods(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->canCallMethods());
	}

	public function changeKeyCaseArray(?int $case): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->changeKeyCaseArray($case));
	}

	public function chunkArray(Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->chunkArray($lengthType, $preserveKeys));
	}

	public function exponentiate(Type $exponent): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->exponentiate($exponent));
	}

	public function fillKeysArray(Type $valueType): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->fillKeysArray($valueType));
	}

	public function filterArrayRemovingFalsey(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->filterArrayRemovingFalsey());
	}

	public function flipArray(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->flipArray());
	}

	public function getAlwaysLooselyEqualType(PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getAlwaysLooselyEqualType($phpVersion));
	}

	public function getArraySize(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getArraySize());
	}

	public function getArrays(): array
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getArrays());
	}

	public function getCallableParametersAcceptors(ClassMemberAccessAnswerer $scope): array
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getCallableParametersAcceptors($scope));
	}

	public function getClassStringObjectType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getClassStringObjectType());
	}

	public function getClassStringType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getClassStringType());
	}

	public function getConstant(string $constantName): ClassConstantReflection
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getConstant($constantName));
	}

	public function getConstantArrays(): array
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getConstantArrays());
	}

	public function getConstantScalarTypes(): array
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getConstantScalarTypes());
	}

	public function getConstantScalarValues(): array
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getConstantScalarValues());
	}

	public function getConstantStrings(): array
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getConstantStrings());
	}

	public function getEnumCaseObject(): ?EnumCaseObjectType
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getEnumCaseObject());
	}

	public function getEnumCases(): array
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getEnumCases());
	}

	public function getFiniteTypes(): array
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getFiniteTypes());
	}

	public function getFirstIterableKeyType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getFirstIterableKeyType());
	}

	public function getFirstIterableValueType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getFirstIterableValueType());
	}

	public function getGreaterOrEqualType(PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getGreaterOrEqualType($phpVersion));
	}

	public function getGreaterType(PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getGreaterType($phpVersion));
	}

	public function getInstanceProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getInstanceProperty($propertyName, $scope));
	}

	public function getIterableKeyType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getIterableKeyType());
	}

	public function getIterableValueType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getIterableValueType());
	}

	public function getKeysArray(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getKeysArray());
	}

	public function getKeysArrayFiltered(Type $filterValueType, TrinaryLogic $strict): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getKeysArrayFiltered($filterValueType, $strict));
	}

	public function getKindMask(): int
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getKindMask());
	}

	public function getLastIterableKeyType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getLastIterableKeyType());
	}

	public function getLastIterableValueType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getLastIterableValueType());
	}

	public function getMethod(string $methodName, ClassMemberAccessAnswerer $scope): ExtendedMethodReflection
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getMethod($methodName, $scope));
	}

	public function getObjectClassNames(): array
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getObjectClassNames());
	}

	public function getObjectClassReflections(): array
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getObjectClassReflections());
	}

	public function getObjectTypeOrClassStringObjectType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getObjectTypeOrClassStringObjectType());
	}

	public function getOffsetValueType(Type $offsetType): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getOffsetValueType($offsetType));
	}

	public function getPossiblyLooselyEqualType(PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getPossiblyLooselyEqualType($phpVersion));
	}

	public function getProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getProperty($propertyName, $scope));
	}

	public function getSmallerOrEqualType(PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getSmallerOrEqualType($phpVersion));
	}

	public function getSmallerType(PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getSmallerType($phpVersion));
	}

	public function getStaticProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getStaticProperty($propertyName, $scope));
	}

	public function getStringRefinement(): ?int
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getStringRefinement());
	}

	public function getTemplateType(string $ancestorClassName, string $templateTypeName): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getTemplateType($ancestorClassName, $templateTypeName));
	}

	public function getUnresolvedInstancePropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getUnresolvedInstancePropertyPrototype($propertyName, $scope));
	}

	public function getUnresolvedMethodPrototype(string $methodName, ClassMemberAccessAnswerer $scope): UnresolvedMethodPrototypeReflection
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getUnresolvedMethodPrototype($methodName, $scope));
	}

	public function getUnresolvedPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getUnresolvedPropertyPrototype($propertyName, $scope));
	}

	public function getUnresolvedStaticPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getUnresolvedStaticPropertyPrototype($propertyName, $scope));
	}

	public function getValuesArray(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->getValuesArray());
	}

	public function hasConstant(string $constantName): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->hasConstant($constantName));
	}

	public function hasInstanceProperty(string $propertyName): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->hasInstanceProperty($propertyName));
	}

	public function hasMethod(string $methodName): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->hasMethod($methodName));
	}

	public function hasOffsetValueType(Type $offsetType): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->hasOffsetValueType($offsetType));
	}

	public function hasProperty(string $propertyName): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->hasProperty($propertyName));
	}

	public function hasStaticProperty(string $propertyName): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->hasStaticProperty($propertyName));
	}

	public function intersectKeyArray(Type $otherArraysType): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->intersectKeyArray($otherArraysType));
	}

	public function isArray(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isArray());
	}

	public function isBoolean(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isBoolean());
	}

	public function isCallable(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isCallable());
	}

	public function isClassString(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isClassString());
	}

	public function isCloneable(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isCloneable());
	}

	public function isConstantArray(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isConstantArray());
	}

	public function isConstantScalarValue(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isConstantScalarValue());
	}

	public function isConstantValue(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isConstantValue());
	}

	public function isDecimalIntegerString(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isDecimalIntegerString());
	}

	public function isEnum(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isEnum());
	}

	public function isFalse(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isFalse());
	}

	public function isFloat(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isFloat());
	}

	public function isGreaterThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isGreaterThan($otherType, $phpVersion));
	}

	public function isGreaterThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isGreaterThanOrEqual($otherType, $phpVersion));
	}

	public function isInteger(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isInteger());
	}

	public function isIterable(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isIterable());
	}

	public function isIterableAtLeastOnce(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isIterableAtLeastOnce());
	}

	public function isList(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isList());
	}

	public function isLiteralString(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isLiteralString());
	}

	public function isLowercaseString(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isLowercaseString());
	}

	public function isNonEmptyString(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isNonEmptyString());
	}

	public function isNonFalsyString(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isNonFalsyString());
	}

	public function isNull(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isNull());
	}

	public function isNumericString(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isNumericString());
	}

	public function isObject(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isObject());
	}

	public function isOffsetAccessLegal(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isOffsetAccessLegal());
	}

	public function isOffsetAccessible(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isOffsetAccessible());
	}

	public function isOversizedArray(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isOversizedArray());
	}

	public function isScalar(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isScalar());
	}

	public function isSmallerThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isSmallerThan($otherType, $phpVersion));
	}

	public function isSmallerThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isSmallerThanOrEqual($otherType, $phpVersion));
	}

	public function isString(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isString());
	}

	public function isTrue(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isTrue());
	}

	public function isUppercaseString(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isUppercaseString());
	}

	public function isValidVariance(Type $a, Type $b, bool $strict = false): IsSuperTypeOfResult
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isValidVariance($a, $b, $strict));
	}

	public function isVoid(): TrinaryLogic
	{
		return $this->delegate(static fn (TemplateType $template) => $template->isVoid());
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		return $this->delegate(static fn (TemplateType $template) => $template->looseCompare($type, $phpVersion));
	}

	public function makeAllArrayKeysOptional(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->makeAllArrayKeysOptional());
	}

	public function makeListMaybe(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->makeListMaybe());
	}

	public function mapKeyType(callable $cb): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->mapKeyType($cb));
	}

	public function mapValueType(callable $cb): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->mapValueType($cb));
	}

	public function popArray(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->popArray());
	}

	public function reverseArray(TrinaryLogic $preserveKeys): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->reverseArray($preserveKeys));
	}

	public function searchArray(Type $needleType, ?TrinaryLogic $strict = null): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->searchArray($needleType, $strict));
	}

	public function setExistingOffsetValueType(Type $offsetType, Type $valueType): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->setExistingOffsetValueType($offsetType, $valueType));
	}

	public function setOffsetValueType(?Type $offsetType, Type $valueType, bool $unionValues = true): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->setOffsetValueType($offsetType, $valueType, $unionValues));
	}

	public function shiftArray(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->shiftArray());
	}

	public function shuffleArray(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->shuffleArray());
	}

	public function sliceArray(Type $offsetType, Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->sliceArray($offsetType, $lengthType, $preserveKeys));
	}

	public function spliceArray(Type $offsetType, Type $lengthType, Type $replacementType): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->spliceArray($offsetType, $lengthType, $replacementType));
	}

	public function stringConcatenate(Type $right, PhpVersion $phpVersion): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->stringConcatenate($right, $phpVersion));
	}

	public function toAbsoluteNumber(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toAbsoluteNumber());
	}

	public function toArray(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toArray());
	}

	public function toArrayKey(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toArrayKey());
	}

	public function toBitwiseNotType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toBitwiseNotType());
	}

	public function toBoolean(): BooleanType
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toBoolean());
	}

	public function toClassConstantType(ReflectionProvider $reflectionProvider): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toClassConstantType($reflectionProvider));
	}

	public function toCoercedArgumentType(bool $strictTypes): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toCoercedArgumentType($strictTypes));
	}

	public function toExactNumberSet(): ?NumberSet
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toExactNumberSet());
	}

	public function toFloat(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toFloat());
	}

	public function toGetClassResultType(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toGetClassResultType());
	}

	public function toInteger(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toInteger());
	}

	public function toNativePhpTypeNode(NativeTypePosition $position)
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toNativePhpTypeNode($position));
	}

	public function toNumber(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toNumber());
	}

	public function toNumberSet(): ?NumberSet
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toNumberSet());
	}

	public function toObjectTypeForInstanceofCheck(): ClassNameToObjectTypeResult
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toObjectTypeForInstanceofCheck());
	}

	public function toObjectTypeForIsACheck(Type $objectOrClassType, bool $allowString, bool $allowSameClass): ClassNameToObjectTypeResult
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toObjectTypeForIsACheck($objectOrClassType, $allowString, $allowSameClass));
	}

	public function toString(): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toString());
	}

	public function toValueSet(): ValueSet
	{
		return $this->delegate(static fn (TemplateType $template) => $template->toValueSet());
	}

	public function truncateListToSize(Type $sizeType): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->truncateListToSize($sizeType));
	}

	public function tryIntersect(Type $otherType): ?Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->tryIntersect($otherType));
	}

	public function tryRemove(Type $typeToRemove): ?Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->tryRemove($typeToRemove));
	}

	public function tryUnion(Type $otherType): ?Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->tryUnion($otherType));
	}

	public function unsetOffset(Type $offsetType): Type
	{
		return $this->delegate(static fn (TemplateType $template) => $template->unsetOffset($offsetType));
	}

	private function refersToSameTemplate(Type $type): bool
	{
		return $type instanceof TemplateType
			&& $type->getName() === $this->name
			&& $type->getScope()->equals($this->scope);
	}

	private function findTemplate(): ?TemplateType
	{
		return $this->isArgument() ? $this->target->getArgumentTemplate() : $this->target->getTemplate();
	}

	/**
	 * The template once it exists, before that the template without its bound.
	 */
	private function getTemplate(): TemplateType
	{
		return $this->findTemplate() ?? $this->getUnboundedTemplate();
	}

	private function getUnboundedTemplate(): TemplateType
	{
		return TemplateTypeFactory::create($this->scope, $this->name, null, $this->variance, $this->strategy);
	}

	/**
	 * Asks the template this refers to. An operation that comes back to this reference
	 * through the bound asks the template without its bound instead, so it ends.
	 *
	 * @template TResult
	 * @param callable(TemplateType): TResult $callback
	 * @return TResult
	 */
	private function delegate(callable $callback)
	{
		if ($this->delegating) {
			return $callback($this->getUnboundedTemplate());
		}

		$this->delegating = true;
		try {
			return $callback($this->getTemplate());
		} finally {
			$this->delegating = false;
		}
	}

}
