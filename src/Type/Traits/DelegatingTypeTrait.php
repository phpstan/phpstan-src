<?php declare(strict_types = 1);

namespace PHPStan\Type\Traits;

use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\Type\UnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedPropertyPrototypeReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\BooleanType;
use PHPStan\Type\ClassNameToObjectTypeResult;
use PHPStan\Type\CompoundType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\NativeTypePosition;
use PHPStan\Type\Type;
use PHPStan\Type\ValueSet;

/**
 * Answers every question like the type getDelegate() returns.
 *
 * LateResolvableTypeTrait builds on it with the type a LateResolvableType resolves to.
 * RecursiveType and RecursiveTypeReference use it directly: they answer like the type
 * they unfold to, or like the RecursiveType they refer to, but they are not
 * LateResolvableTypes, because resolving them away would unfold them forever.
 */
trait DelegatingTypeTrait
{

	use OperatorTypeTrait;

	public function getObjectClassNames(): array
	{
		return $this->getDelegate()->getObjectClassNames();
	}

	public function getObjectClassReflections(): array
	{
		return $this->getDelegate()->getObjectClassReflections();
	}

	public function getArrays(): array
	{
		return $this->getDelegate()->getArrays();
	}

	public function getConstantArrays(): array
	{
		return $this->getDelegate()->getConstantArrays();
	}

	public function getConstantStrings(): array
	{
		return $this->getDelegate()->getConstantStrings();
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		return $this->getDelegate()->accepts($type, $strictTypes);
	}

	public function getTemplateType(string $ancestorClassName, string $templateTypeName): Type
	{
		return $this->getDelegate()->getTemplateType($ancestorClassName, $templateTypeName);
	}

	public function isObject(): TrinaryLogic
	{
		return $this->getDelegate()->isObject();
	}

	public function getClassStringType(): Type
	{
		return $this->getDelegate()->getClassStringType();
	}

	public function isEnum(): TrinaryLogic
	{
		return $this->getDelegate()->isEnum();
	}

	public function canAccessProperties(): TrinaryLogic
	{
		return $this->getDelegate()->canAccessProperties();
	}

	public function hasProperty(string $propertyName): TrinaryLogic
	{
		return $this->getDelegate()->hasProperty($propertyName);
	}

	public function getProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getDelegate()->getProperty($propertyName, $scope);
	}

	public function getUnresolvedPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		return $this->getDelegate()->getUnresolvedPropertyPrototype($propertyName, $scope);
	}

	public function hasInstanceProperty(string $propertyName): TrinaryLogic
	{
		return $this->getDelegate()->hasInstanceProperty($propertyName);
	}

	public function getInstanceProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getDelegate()->getInstanceProperty($propertyName, $scope);
	}

	public function getUnresolvedInstancePropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		return $this->getDelegate()->getUnresolvedInstancePropertyPrototype($propertyName, $scope);
	}

	public function hasStaticProperty(string $propertyName): TrinaryLogic
	{
		return $this->getDelegate()->hasStaticProperty($propertyName);
	}

	public function getStaticProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getDelegate()->getStaticProperty($propertyName, $scope);
	}

	public function getUnresolvedStaticPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		return $this->getDelegate()->getUnresolvedStaticPropertyPrototype($propertyName, $scope);
	}

	public function canCallMethods(): TrinaryLogic
	{
		return $this->getDelegate()->canCallMethods();
	}

	public function hasMethod(string $methodName): TrinaryLogic
	{
		return $this->getDelegate()->hasMethod($methodName);
	}

	public function getMethod(string $methodName, ClassMemberAccessAnswerer $scope): ExtendedMethodReflection
	{
		return $this->getDelegate()->getMethod($methodName, $scope);
	}

	public function getUnresolvedMethodPrototype(string $methodName, ClassMemberAccessAnswerer $scope): UnresolvedMethodPrototypeReflection
	{
		return $this->getDelegate()->getUnresolvedMethodPrototype($methodName, $scope);
	}

	public function canAccessConstants(): TrinaryLogic
	{
		return $this->getDelegate()->canAccessConstants();
	}

	public function hasConstant(string $constantName): TrinaryLogic
	{
		return $this->getDelegate()->hasConstant($constantName);
	}

	public function getConstant(string $constantName): ClassConstantReflection
	{
		return $this->getDelegate()->getConstant($constantName);
	}

	public function isIterable(): TrinaryLogic
	{
		return $this->getDelegate()->isIterable();
	}

	public function isIterableAtLeastOnce(): TrinaryLogic
	{
		return $this->getDelegate()->isIterableAtLeastOnce();
	}

	public function getArraySize(): Type
	{
		return $this->getDelegate()->getArraySize();
	}

	public function getIterableKeyType(): Type
	{
		return $this->getDelegate()->getIterableKeyType();
	}

	public function getFirstIterableKeyType(): Type
	{
		return $this->getDelegate()->getFirstIterableKeyType();
	}

	public function getLastIterableKeyType(): Type
	{
		return $this->getDelegate()->getLastIterableKeyType();
	}

	public function getIterableValueType(): Type
	{
		return $this->getDelegate()->getIterableValueType();
	}

	public function getFirstIterableValueType(): Type
	{
		return $this->getDelegate()->getFirstIterableValueType();
	}

	public function getLastIterableValueType(): Type
	{
		return $this->getDelegate()->getLastIterableValueType();
	}

	public function isArray(): TrinaryLogic
	{
		return $this->getDelegate()->isArray();
	}

	public function isConstantArray(): TrinaryLogic
	{
		return $this->getDelegate()->isConstantArray();
	}

	public function isOversizedArray(): TrinaryLogic
	{
		return $this->getDelegate()->isOversizedArray();
	}

	public function isList(): TrinaryLogic
	{
		return $this->getDelegate()->isList();
	}

	public function isOffsetAccessible(): TrinaryLogic
	{
		return $this->getDelegate()->isOffsetAccessible();
	}

	public function isOffsetAccessLegal(): TrinaryLogic
	{
		return $this->getDelegate()->isOffsetAccessLegal();
	}

	public function hasOffsetValueType(Type $offsetType): TrinaryLogic
	{
		return $this->getDelegate()->hasOffsetValueType($offsetType);
	}

	public function getOffsetValueType(Type $offsetType): Type
	{
		return $this->getDelegate()->getOffsetValueType($offsetType);
	}

	public function setOffsetValueType(?Type $offsetType, Type $valueType, bool $unionValues = true): Type
	{
		return $this->getDelegate()->setOffsetValueType($offsetType, $valueType);
	}

	public function setExistingOffsetValueType(Type $offsetType, Type $valueType): Type
	{
		return $this->getDelegate()->setExistingOffsetValueType($offsetType, $valueType);
	}

	public function unsetOffset(Type $offsetType): Type
	{
		return $this->getDelegate()->unsetOffset($offsetType);
	}

	public function getKeysArrayFiltered(Type $filterValueType, TrinaryLogic $strict): Type
	{
		return $this->getDelegate()->getKeysArrayFiltered($filterValueType, $strict);
	}

	public function getKeysArray(): Type
	{
		return $this->getDelegate()->getKeysArray();
	}

	public function getValuesArray(): Type
	{
		return $this->getDelegate()->getValuesArray();
	}

	public function chunkArray(Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		return $this->getDelegate()->chunkArray($lengthType, $preserveKeys);
	}

	public function fillKeysArray(Type $valueType): Type
	{
		return $this->getDelegate()->fillKeysArray($valueType);
	}

	public function flipArray(): Type
	{
		return $this->getDelegate()->flipArray();
	}

	public function intersectKeyArray(Type $otherArraysType): Type
	{
		return $this->getDelegate()->intersectKeyArray($otherArraysType);
	}

	public function popArray(): Type
	{
		return $this->getDelegate()->popArray();
	}

	public function reverseArray(TrinaryLogic $preserveKeys): Type
	{
		return $this->getDelegate()->reverseArray($preserveKeys);
	}

	public function searchArray(Type $needleType, ?TrinaryLogic $strict = null): Type
	{
		return $this->getDelegate()->searchArray($needleType, $strict);
	}

	public function shiftArray(): Type
	{
		return $this->getDelegate()->shiftArray();
	}

	public function shuffleArray(): Type
	{
		return $this->getDelegate()->shuffleArray();
	}

	public function sliceArray(Type $offsetType, Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		return $this->getDelegate()->sliceArray($offsetType, $lengthType, $preserveKeys);
	}

	public function spliceArray(Type $offsetType, Type $lengthType, Type $replacementType): Type
	{
		return $this->getDelegate()->spliceArray($offsetType, $lengthType, $replacementType);
	}

	public function truncateListToSize(Type $sizeType): Type
	{
		return $this->getDelegate()->truncateListToSize($sizeType);
	}

	public function makeListMaybe(): Type
	{
		return $this->getDelegate()->makeListMaybe();
	}

	public function mapValueType(callable $cb): Type
	{
		return $this->getDelegate()->mapValueType($cb);
	}

	public function mapKeyType(callable $cb): Type
	{
		return $this->getDelegate()->mapKeyType($cb);
	}

	public function makeAllArrayKeysOptional(): Type
	{
		return $this->getDelegate()->makeAllArrayKeysOptional();
	}

	public function changeKeyCaseArray(?int $case): Type
	{
		return $this->getDelegate()->changeKeyCaseArray($case);
	}

	public function filterArrayRemovingFalsey(): Type
	{
		return $this->getDelegate()->filterArrayRemovingFalsey();
	}

	public function isCallable(): TrinaryLogic
	{
		return $this->getDelegate()->isCallable();
	}

	public function getEnumCases(): array
	{
		return $this->getDelegate()->getEnumCases();
	}

	public function getEnumCaseObject(): ?EnumCaseObjectType
	{
		return $this->getDelegate()->getEnumCaseObject();
	}

	public function getCallableParametersAcceptors(ClassMemberAccessAnswerer $scope): array
	{
		return $this->getDelegate()->getCallableParametersAcceptors($scope);
	}

	public function isCloneable(): TrinaryLogic
	{
		return $this->getDelegate()->isCloneable();
	}

	public function toBoolean(): BooleanType
	{
		return $this->getDelegate()->toBoolean();
	}

	public function toNumber(): Type
	{
		return $this->getDelegate()->toNumber();
	}

	public function toBitwiseNotType(): Type
	{
		return $this->getDelegate()->toBitwiseNotType();
	}

	public function toGetClassResultType(): Type
	{
		return $this->getDelegate()->toGetClassResultType();
	}

	public function toClassConstantType(ReflectionProvider $reflectionProvider): Type
	{
		return $this->getDelegate()->toClassConstantType($reflectionProvider);
	}

	public function toObjectTypeForInstanceofCheck(): ClassNameToObjectTypeResult
	{
		return $this->getDelegate()->toObjectTypeForInstanceofCheck();
	}

	public function toObjectTypeForIsACheck(Type $objectOrClassType, bool $allowString, bool $allowSameClass): ClassNameToObjectTypeResult
	{
		return $this->getDelegate()->toObjectTypeForIsACheck($objectOrClassType, $allowString, $allowSameClass);
	}

	public function toAbsoluteNumber(): Type
	{
		return $this->getDelegate()->toAbsoluteNumber();
	}

	public function toInteger(): Type
	{
		return $this->getDelegate()->toInteger();
	}

	public function toFloat(): Type
	{
		return $this->getDelegate()->toFloat();
	}

	public function toString(): Type
	{
		return $this->getDelegate()->toString();
	}

	public function toArray(): Type
	{
		return $this->getDelegate()->toArray();
	}

	public function toArrayKey(): Type
	{
		return $this->getDelegate()->toArrayKey();
	}

	public function toCoercedArgumentType(bool $strictTypes): Type
	{
		return $this->getDelegate()->toCoercedArgumentType($strictTypes);
	}

	public function isSmallerThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->getDelegate()->isSmallerThan($otherType, $phpVersion);
	}

	public function isSmallerThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->getDelegate()->isSmallerThanOrEqual($otherType, $phpVersion);
	}

	public function getKindMask(): int
	{
		return $this->getDelegate()->getKindMask();
	}

	/** Stays unresolved: TypeCombinator keeps it apart instead of merging what it resolves to. */
	public function tryUnion(Type $otherType): ?Type
	{
		return null;
	}

	public function tryIntersect(Type $otherType): ?Type
	{
		return null;
	}

	public function isNull(): TrinaryLogic
	{
		return $this->getDelegate()->isNull();
	}

	public function isConstantValue(): TrinaryLogic
	{
		return $this->getDelegate()->isConstantValue();
	}

	public function isConstantScalarValue(): TrinaryLogic
	{
		return $this->getDelegate()->isConstantScalarValue();
	}

	public function getConstantScalarTypes(): array
	{
		return $this->getDelegate()->getConstantScalarTypes();
	}

	public function getConstantScalarValues(): array
	{
		return $this->getDelegate()->getConstantScalarValues();
	}

	public function isTrue(): TrinaryLogic
	{
		return $this->getDelegate()->isTrue();
	}

	public function isFalse(): TrinaryLogic
	{
		return $this->getDelegate()->isFalse();
	}

	public function isBoolean(): TrinaryLogic
	{
		return $this->getDelegate()->isBoolean();
	}

	public function isFloat(): TrinaryLogic
	{
		return $this->getDelegate()->isFloat();
	}

	public function isInteger(): TrinaryLogic
	{
		return $this->getDelegate()->isInteger();
	}

	public function isString(): TrinaryLogic
	{
		return $this->getDelegate()->isString();
	}

	public function isNumericString(): TrinaryLogic
	{
		return $this->getDelegate()->isNumericString();
	}

	public function isDecimalIntegerString(): TrinaryLogic
	{
		return $this->getDelegate()->isDecimalIntegerString();
	}

	public function isNonEmptyString(): TrinaryLogic
	{
		return $this->getDelegate()->isNonEmptyString();
	}

	public function isNonFalsyString(): TrinaryLogic
	{
		return $this->getDelegate()->isNonFalsyString();
	}

	public function isLiteralString(): TrinaryLogic
	{
		return $this->getDelegate()->isLiteralString();
	}

	public function getStringRefinement(): ?int
	{
		return null;
	}

	public function isLowercaseString(): TrinaryLogic
	{
		return $this->getDelegate()->isLowercaseString();
	}

	public function isUppercaseString(): TrinaryLogic
	{
		return $this->getDelegate()->isUppercaseString();
	}

	public function isClassString(): TrinaryLogic
	{
		return $this->getDelegate()->isClassString();
	}

	public function getClassStringObjectType(): Type
	{
		return $this->getDelegate()->getClassStringObjectType();
	}

	public function getObjectTypeOrClassStringObjectType(): Type
	{
		return $this->getDelegate()->getObjectTypeOrClassStringObjectType();
	}

	public function isVoid(): TrinaryLogic
	{
		return $this->getDelegate()->isVoid();
	}

	public function isScalar(): TrinaryLogic
	{
		return $this->getDelegate()->isScalar();
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		return new BooleanType();
	}

	public function getSmallerType(PhpVersion $phpVersion): Type
	{
		return $this->getDelegate()->getSmallerType($phpVersion);
	}

	public function getSmallerOrEqualType(PhpVersion $phpVersion): Type
	{
		return $this->getDelegate()->getSmallerOrEqualType($phpVersion);
	}

	public function getGreaterType(PhpVersion $phpVersion): Type
	{
		return $this->getDelegate()->getGreaterType($phpVersion);
	}

	public function getGreaterOrEqualType(PhpVersion $phpVersion): Type
	{
		return $this->getDelegate()->getGreaterOrEqualType($phpVersion);
	}

	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
	{
		return $this->getDelegate()->inferTemplateTypes($receivedType);
	}

	public function tryRemove(Type $typeToRemove): ?Type
	{
		return $this->getDelegate()->tryRemove($typeToRemove);
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		$result = $this->getDelegate();

		if ($result instanceof CompoundType) {
			return $result->isSubTypeOf($otherType);
		}

		return $otherType->isSuperTypeOf($result);
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		$result = $this->getDelegate();

		if ($result instanceof CompoundType) {
			return $result->isAcceptedBy($acceptingType, $strictTypes);
		}

		return $acceptingType->accepts($result, $strictTypes);
	}

	public function isGreaterThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		$result = $this->getDelegate();

		if ($result instanceof CompoundType) {
			return $result->isGreaterThan($otherType, $phpVersion);
		}

		return $otherType->isSmallerThan($result, $phpVersion);
	}

	public function isGreaterThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		$result = $this->getDelegate();

		if ($result instanceof CompoundType) {
			return $result->isGreaterThanOrEqual($otherType, $phpVersion);
		}

		return $otherType->isSmallerThanOrEqual($result, $phpVersion);
	}

	public function arithmeticPower(Type $exponent, PhpVersion $phpVersion): Type
	{
		return $this->getDelegate()->arithmeticPower($exponent, $phpVersion);
	}

	public function getFiniteTypes(): array
	{
		return $this->getDelegate()->getFiniteTypes();
	}

	public function toNativePhpTypeNode(NativeTypePosition $position)
	{
		return $this->getDelegate()->toNativePhpTypeNode($position);
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		return $this->getDelegate()->hasUnresolvedTemplateArgumentType();
	}

	public function toValueSet(): ValueSet
	{
		return $this->getDelegate()->toValueSet();
	}

	abstract protected function getDelegate(): Type;

}
