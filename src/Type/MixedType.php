<?php declare(strict_types = 1);

namespace PHPStan\Type;

use ArrayAccess;
use PhpParser\Node\Identifier;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\Dummy\DummyClassConstantReflection;
use PHPStan\Reflection\Dummy\DummyMethodReflection;
use PHPStan\Reflection\Dummy\DummyPropertyReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\TrivialParametersAcceptor;
use PHPStan\Reflection\Type\CallbackUnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\CallbackUnresolvedPropertyPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedPropertyPrototypeReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\AccessoryDecimalIntegerStringType;
use PHPStan\Type\Accessory\AccessoryLiteralStringType;
use PHPStan\Type\Accessory\AccessoryLowercaseStringType;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\Accessory\AccessoryNumericStringType;
use PHPStan\Type\Accessory\AccessoryUppercaseStringType;
use PHPStan\Type\Accessory\OversizedArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\Generic\TemplateMixedType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Traits\NonGeneralizableTypeTrait;
use PHPStan\Type\Traits\NonGenericTypeTrait;
use PHPStan\Type\Traits\OperatorTypeTrait;
use PHPStan\Type\Traits\SubstractableTypeTrait;
use PHPStan\Type\Traits\UndecidedComparisonCompoundTypeTrait;
use function get_class;
use function sprintf;

/** @api */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/MixedType.cpp')]
class MixedType implements CompoundType, SubtractableType
{

	use NonGenericTypeTrait;
	use UndecidedComparisonCompoundTypeTrait;
	use NonGeneralizableTypeTrait;
	use SubstractableTypeTrait;
	use OperatorTypeTrait;

	private ?Type $subtractedType;

	private ?Type $witnessType;

	/**
	 * @api
	 * @param Type|null $witnessType What some path is known to produce, which a union with mixed would otherwise lose, as `mixed+int` of `$c ? $mixed : 1`. Only RuleLevelHelper::accepts() reads it.
	 */
	public function __construct(
		private bool $isExplicitMixed = false,
		?Type $subtractedType = null,
		?Type $witnessType = null,
	)
	{
		if ($subtractedType instanceof NeverType) {
			$subtractedType = null;
		}

		if ($witnessType instanceof NeverType || $witnessType instanceof self) {
			$witnessType = null;
		}

		$this->subtractedType = $subtractedType;
		$this->witnessType = $witnessType;
	}

	public function getReferencedClasses(): array
	{
		return [];
	}

	public function getObjectClassNames(): array
	{
		return [];
	}

	public function getObjectClassReflections(): array
	{
		return [];
	}

	public function getArrays(): array
	{
		return [];
	}

	public function getConstantArrays(): array
	{
		return [];
	}

	public function getConstantStrings(): array
	{
		return [];
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		return AcceptsResult::createYes();
	}

	public function isSuperTypeOfMixed(MixedType $type): IsSuperTypeOfResult
	{
		if ($this->subtractedType === null) {
			if ($this->isExplicitMixed) {
				if ($type->isExplicitMixed) {
					return IsSuperTypeOfResult::createYes();
				}
				return IsSuperTypeOfResult::createMaybe();
			}

			return IsSuperTypeOfResult::createYes();
		}

		if ($type->subtractedType === null) {
			return IsSuperTypeOfResult::createMaybe();
		}

		$isSuperType = $type->subtractedType->isSuperTypeOf($this->subtractedType);
		if ($isSuperType->yes()) {
			if ($this->isExplicitMixed) {
				if ($type->isExplicitMixed) {
					return IsSuperTypeOfResult::createYes();
				}
				return IsSuperTypeOfResult::createMaybe();
			}

			return IsSuperTypeOfResult::createYes();
		}

		return IsSuperTypeOfResult::createMaybe();
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		if ($this->subtractedType === null || $type instanceof NeverType) {
			return IsSuperTypeOfResult::createYes();
		}

		if ($type instanceof self) {
			if ($type->subtractedType === null) {
				return IsSuperTypeOfResult::createMaybe();
			}
			$isSuperType = $type->subtractedType->isSuperTypeOf($this->subtractedType);
			if ($isSuperType->yes()) {
				return $isSuperType;
			}

			return IsSuperTypeOfResult::createMaybe();
		}

		$result = $this->subtractedType->isSuperTypeOf($type)->negate();
		if ($result->no()) {
			return IsSuperTypeOfResult::createNo([
				sprintf(
					'Type %s has already been eliminated from %s.',
					$this->subtractedType->describe(VerbosityLevel::precise()),
					$this->describe(VerbosityLevel::typeOnly()),
				),
			]);
		}

		return $result;
	}

	public function setOffsetValueType(?Type $offsetType, Type $valueType, bool $unionValues = true): Type
	{
		return new self($this->isExplicitMixed);
	}

	public function setExistingOffsetValueType(Type $offsetType, Type $valueType): Type
	{
		return new self($this->isExplicitMixed);
	}

	public function unsetOffset(Type $offsetType): Type
	{
		if ($this->subtractedType !== null) {
			return new self($this->isExplicitMixed, TypeCombinator::remove($this->subtractedType, new ConstantArrayType([], [])));
		}
		return $this;
	}

	public function getKeysArrayFiltered(Type $filterValueType, TrinaryLogic $strict): Type
	{
		return $this->getKeysArray();
	}

	public function getKeysArray(): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new UnionType([new IntegerType(), new StringType()])), new AccessoryArrayListType()]);
	}

	public function getValuesArray(): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType($this->isExplicitMixed)), new AccessoryArrayListType()]);
	}

	public function chunkArray(Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType($this->isExplicitMixed)), new AccessoryArrayListType()]);
	}

	public function fillKeysArray(Type $valueType): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType($this->getIterableValueType()->toArrayKey(), $valueType);
	}

	public function flipArray(): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(new MixedType($this->isExplicitMixed), new MixedType($this->isExplicitMixed));
	}

	public function intersectKeyArray(Type $otherArraysType): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(new MixedType($this->isExplicitMixed), new MixedType($this->isExplicitMixed));
	}

	public function popArray(): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(new MixedType($this->isExplicitMixed), new MixedType($this->isExplicitMixed));
	}

	public function reverseArray(TrinaryLogic $preserveKeys): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(new MixedType($this->isExplicitMixed), new MixedType($this->isExplicitMixed));
	}

	public function searchArray(Type $needleType, ?TrinaryLogic $strict = null): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new UnionType([new IntegerType(), new StringType(), new ConstantBooleanType(false)]);
	}

	public function shiftArray(): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(new MixedType($this->isExplicitMixed), new MixedType($this->isExplicitMixed));
	}

	public function shuffleArray(): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType($this->isExplicitMixed)), new AccessoryArrayListType()]);
	}

	public function sliceArray(Type $offsetType, Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(new MixedType($this->isExplicitMixed), new MixedType($this->isExplicitMixed));
	}

	public function spliceArray(Type $offsetType, Type $lengthType, Type $replacementType): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(new MixedType($this->isExplicitMixed), new MixedType($this->isExplicitMixed));
	}

	public function truncateListToSize(Type $sizeType): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return $this;
	}

	public function makeListMaybe(): Type
	{
		// `mixed` doesn't track list-ness; nothing to weaken.
		return $this;
	}

	public function mapValueType(callable $cb): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(
			new MixedType($this->isExplicitMixed),
			$cb(new MixedType($this->isExplicitMixed)),
		);
	}

	public function mapKeyType(callable $cb): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(
			$cb(new MixedType($this->isExplicitMixed)),
			new MixedType($this->isExplicitMixed),
		);
	}

	public function makeAllArrayKeysOptional(): Type
	{
		// `mixed` is already arbitrary; nothing to weaken.
		return $this;
	}

	public function changeKeyCaseArray(?int $case): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(new MixedType($this->isExplicitMixed), new MixedType($this->isExplicitMixed));
	}

	public function filterArrayRemovingFalsey(): Type
	{
		if ($this->isArray()->no()) {
			return new ErrorType();
		}

		return new ArrayType(new MixedType($this->isExplicitMixed), new MixedType($this->isExplicitMixed));
	}

	public function isCallable(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new CallableType())->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function getEnumCases(): array
	{
		return [];
	}

	public function getEnumCaseObject(): ?EnumCaseObjectType
	{
		return null;
	}

	public function getCallableParametersAcceptors(ClassMemberAccessAnswerer $scope): array
	{
		return [new TrivialParametersAcceptor()];
	}

	public function equals(Type $type): bool
	{
		if (get_class($type) !== static::class) {
			return false;
		}

		if ($this->subtractedType === null) {
			if ($type->subtractedType === null) {
				return $this->witnessEquals($type);
			}

			return false;
		}

		if ($type->subtractedType === null) {
			return false;
		}

		if (!$this->subtractedType->equals($type->subtractedType)) {
			return false;
		}

		return $this->witnessEquals($type);
	}

	private function witnessEquals(self $type): bool
	{
		if ($this->witnessType === null || $type->witnessType === null) {
			return $this->witnessType === $type->witnessType;
		}

		return $this->witnessType->equals($type->witnessType);
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		if ($otherType instanceof self && !$otherType instanceof TemplateMixedType) {
			return IsSuperTypeOfResult::createYes();
		}

		if ($this->subtractedType !== null) {
			$isSuperType = $this->subtractedType->isSuperTypeOf($otherType);
			if ($isSuperType->yes()) {
				return IsSuperTypeOfResult::createNo();
			}
		}

		return IsSuperTypeOfResult::createMaybe();
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		$isSuperType = $this->isSuperTypeOf($acceptingType)->toAcceptsResult();
		if ($isSuperType->no()) {
			return $isSuperType;
		}
		return AcceptsResult::createYes();
	}

	public function getTemplateType(string $ancestorClassName, string $templateTypeName): Type
	{
		return new self();
	}

	public function isObject(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new ObjectWithoutClassType())->yes()) {
				return TrinaryLogic::createNo();
			}
		}
		return TrinaryLogic::createMaybe();
	}

	public function getClassStringType(): Type
	{
		return new ClassStringType();
	}

	public function isEnum(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new ObjectWithoutClassType())->yes()) {
				return TrinaryLogic::createNo();
			}
		}
		return TrinaryLogic::createMaybe();
	}

	public function canAccessProperties(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function hasProperty(string $propertyName): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function getProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getUnresolvedPropertyPrototype($propertyName, $scope)->getTransformedProperty();
	}

	public function getUnresolvedPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		$property = new DummyPropertyReflection($propertyName);
		return new CallbackUnresolvedPropertyPrototypeReflection(
			$property,
			$property->getDeclaringClass(),
			false,
			static fn (Type $type): Type => $type,
		);
	}

	public function hasInstanceProperty(string $propertyName): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function getInstanceProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getUnresolvedInstancePropertyPrototype($propertyName, $scope)->getTransformedProperty();
	}

	public function getUnresolvedInstancePropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		$property = new DummyPropertyReflection($propertyName);
		return new CallbackUnresolvedPropertyPrototypeReflection(
			$property,
			$property->getDeclaringClass(),
			false,
			static fn (Type $type): Type => $type,
		);
	}

	public function hasStaticProperty(string $propertyName): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function getStaticProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getUnresolvedStaticPropertyPrototype($propertyName, $scope)->getTransformedProperty();
	}

	public function getUnresolvedStaticPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		$property = new DummyPropertyReflection($propertyName);
		return new CallbackUnresolvedPropertyPrototypeReflection(
			$property,
			$property->getDeclaringClass(),
			false,
			static fn (Type $type): Type => $type,
		);
	}

	public function canCallMethods(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function hasMethod(string $methodName): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function getMethod(string $methodName, ClassMemberAccessAnswerer $scope): ExtendedMethodReflection
	{
		return $this->getUnresolvedMethodPrototype($methodName, $scope)->getTransformedMethod();
	}

	public function getUnresolvedMethodPrototype(string $methodName, ClassMemberAccessAnswerer $scope): UnresolvedMethodPrototypeReflection
	{
		$method = new DummyMethodReflection($methodName);
		return new CallbackUnresolvedMethodPrototypeReflection(
			$method,
			$method->getDeclaringClass(),
			false,
			static fn (Type $type): Type => $type,
		);
	}

	public function canAccessConstants(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function hasConstant(string $constantName): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function getConstant(string $constantName): ClassConstantReflection
	{
		return new DummyClassConstantReflection($constantName);
	}

	public function isCloneable(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function describe(VerbosityLevel $level): string
	{
		return $level->handle(
			static fn (): string => 'mixed',
			static fn (): string => 'mixed',
			fn (): string => 'mixed' . $this->describeSubtractedType($this->subtractedType, $level) . $this->describeWitnessType($level),
			function () use ($level): string {
				$description = 'mixed' . $this->describeSubtractedType($this->subtractedType, $level) . $this->describeWitnessType($level);

				if ($this->isExplicitMixed) {
					$description .= '=explicit';
				} else {
					$description .= '=implicit';
				}

				return $description;
			},
		);
	}

	private function describeWitnessType(VerbosityLevel $level): string
	{
		if ($this->witnessType === null) {
			return '';
		}

		if ($this->witnessType instanceof UnionType) {
			return sprintf('+(%s)', $this->witnessType->describe($level));
		}

		return sprintf('+%s', $this->witnessType->describe($level));
	}

	public function toBoolean(): BooleanType
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(StaticTypeFactory::falsey())->yes()) {
				return new ConstantBooleanType(true);
			}
		}

		return new BooleanType();
	}

	public function toNumber(): Type
	{
		return TypeCombinator::union(
			$this->toInteger(),
			$this->toFloat(),
		);
	}

	public function toBitwiseNotType(): Type
	{
		return new ErrorType();
	}

	public function toGetClassResultType(): Type
	{
		$isObject = $this->isObject();
		if ($isObject->no()) {
			return new ConstantBooleanType(false);
		}

		$classString = $this->getClassStringType();
		if ($isObject->yes()) {
			return $classString;
		}

		return new UnionType([$classString, new ConstantBooleanType(false)]);
	}

	public function toClassConstantType(ReflectionProvider $reflectionProvider): Type
	{
		// `mixed::class` is undefined — the original `TypeTraverser` cb fell
		// through to `ErrorType` for any leaf that wasn't a definite object.
		return new ErrorType();
	}

	public function toObjectTypeForInstanceofCheck(): ClassNameToObjectTypeResult
	{
		return new ClassNameToObjectTypeResult(new MixedType(), false);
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
		return $this->toNumber()->toAbsoluteNumber();
	}

	public function toInteger(): Type
	{
		$castsToZero = new UnionType([
			new NullType(),
			new ConstantBooleanType(false),
			new ConstantIntegerType(0),
			new ConstantArrayType([], []),
			new StringType(),
			new FloatType(), // every 0.x float casts to int(0)
		]);
		if (
			$this->subtractedType !== null
			&& $this->subtractedType->isSuperTypeOf($castsToZero)->yes()
		) {
			return new UnionType([
				IntegerRangeType::fromInterval(null, -1),
				IntegerRangeType::fromInterval(1, null),
			]);
		}

		return new IntegerType();
	}

	public function toFloat(): Type
	{
		return new FloatType();
	}

	public function toString(): Type
	{
		if ($this->subtractedType !== null) {
			$castsToEmptyString = new UnionType([
				new NullType(),
				new ConstantBooleanType(false),
				new ConstantStringType(''),
			]);
			if ($this->subtractedType->isSuperTypeOf($castsToEmptyString)->yes()) {
				$accessories = [
					new StringType(),
					new AccessoryNonEmptyStringType(),
				];

				$castsToZeroString = new UnionType([
					new ConstantFloatType(0.0),
					new ConstantStringType('0'),
					new ConstantIntegerType(0),
				]);
				if ($this->subtractedType->isSuperTypeOf($castsToZeroString)->yes()) {
					$accessories[] = new AccessoryNonFalsyStringType();
				}
				return new IntersectionType(
					$accessories,
				);
			}
		}

		return new StringType();
	}

	public function toArray(): Type
	{
		$mixed = new self($this->isExplicitMixed);

		return new ArrayType($mixed, $mixed);
	}

	public function toArrayKey(): Type
	{
		return new BenevolentUnionType([new IntegerType(), new StringType()]);
	}

	public function toCoercedArgumentType(bool $strictTypes): Type
	{
		return $this;
	}

	public function isIterable(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new IterableType(new MixedType(), new MixedType()))->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isIterableAtLeastOnce(): TrinaryLogic
	{
		return $this->isIterable();
	}

	public function getArraySize(): Type
	{
		if ($this->isIterable()->no()) {
			return new ErrorType();
		}

		return IntegerRangeType::fromInterval(0, null);
	}

	public function getIterableKeyType(): Type
	{
		return new self($this->isExplicitMixed);
	}

	public function getFirstIterableKeyType(): Type
	{
		return new self($this->isExplicitMixed);
	}

	public function getLastIterableKeyType(): Type
	{
		return new self($this->isExplicitMixed);
	}

	public function getIterableValueType(): Type
	{
		return new self($this->isExplicitMixed);
	}

	public function getFirstIterableValueType(): Type
	{
		return new self($this->isExplicitMixed);
	}

	public function getLastIterableValueType(): Type
	{
		return new self($this->isExplicitMixed);
	}

	public function isOffsetAccessible(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			$offsetAccessibles = new UnionType([
				new StringType(),
				new ArrayType(new MixedType(), new MixedType()),
				new ObjectType(ArrayAccess::class),
			]);

			if ($this->subtractedType->isSuperTypeOf($offsetAccessibles)->yes()) {
				return TrinaryLogic::createNo();
			}
		}
		return TrinaryLogic::createMaybe();
	}

	public function isOffsetAccessLegal(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new ObjectWithoutClassType())->yes()) {
				return TrinaryLogic::createYes();
			}
		}
		return TrinaryLogic::createMaybe();
	}

	public function hasOffsetValueType(Type $offsetType): TrinaryLogic
	{
		if ($this->isOffsetAccessible()->no()) {
			return TrinaryLogic::createNo();
		}

		return TrinaryLogic::createMaybe();
	}

	public function getOffsetValueType(Type $offsetType): Type
	{
		return new self($this->isExplicitMixed);
	}

	public function isExplicitMixed(): bool
	{
		return $this->isExplicitMixed;
	}

	public function subtract(Type $type): Type
	{
		if ($type instanceof self && !$type instanceof TemplateType) {
			return new NeverType();
		}
		$witnessType = $this->witnessType !== null ? TypeCombinator::remove($this->witnessType, $type) : null;
		if ($this->subtractedType !== null) {
			$type = TypeCombinator::union($this->subtractedType, $type);
		}

		return $this->recreate($this->isExplicitMixed, $type, $witnessType);
	}

	public function getTypeWithoutSubtractedType(): Type
	{
		return new self($this->isExplicitMixed);
	}

	public function changeSubtractedType(?Type $subtractedType): Type
	{
		return $this->recreate($this->isExplicitMixed, $subtractedType, $this->witnessType);
	}

	/**
	 * Whether a container leaves the type out of its description, as `array` for
	 * `array<mixed>`: a mixed with nothing subtracted, and without a witness at
	 * the levels that print witnesses.
	 *
	 * @phpstan-assert-if-true MixedType $type
	 */
	public static function isBareMixed(?Type $type, VerbosityLevel $level): bool
	{
		if (!$type instanceof self || $type instanceof ErrorType || $type instanceof TemplateType || $type->subtractedType !== null) {
			return false;
		}

		return $type->witnessType === null || $level->isTypeOnly() || $level->isValue();
	}

	public function getWitnessType(): ?Type
	{
		return $this->witnessType;
	}

	public function changeWitnessType(?Type $witnessType): self
	{
		return $this->recreate($this->isExplicitMixed, $this->subtractedType, $witnessType);
	}

	/** A copy of this type with these parts, which a subclass that is a mixed of its own kind keeps its kind in. */
	protected function recreate(bool $isExplicitMixed, ?Type $subtractedType, ?Type $witnessType): self
	{
		return new self($isExplicitMixed, $subtractedType, $witnessType);
	}

	public function getSubtractedType(): ?Type
	{
		return $this->subtractedType;
	}

	public function traverse(callable $cb): Type
	{
		if ($this->witnessType === null) {
			return $this;
		}

		$witnessType = $cb($this->witnessType);
		if ($witnessType === $this->witnessType) {
			return $this;
		}

		return $this->recreate($this->isExplicitMixed, $this->subtractedType, $witnessType);
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		return $this;
	}

	public function isArray(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new ArrayType(new MixedType(), new MixedType()))->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isConstantArray(): TrinaryLogic
	{
		return $this->isArray();
	}

	public function isOversizedArray(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			$oversizedArray = new IntersectionType([
				new ArrayType(new MixedType(), new MixedType()),
				new OversizedArrayType(),
			]);

			if ($this->subtractedType->isSuperTypeOf($oversizedArray)->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isList(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			$list = new IntersectionType([
				new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType()),
				new AccessoryArrayListType(),
			]);

			if ($this->subtractedType->isSuperTypeOf($list)->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function getKindMask(): int
	{
		return TypeKind::ALL;
	}

	public function isNull(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new NullType())->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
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
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new ConstantBooleanType(true))->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isFalse(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new ConstantBooleanType(false))->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isBoolean(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new BooleanType())->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isFloat(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new FloatType())->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isInteger(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new IntegerType())->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isString(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new StringType())->yes()) {
				return TrinaryLogic::createNo();
			}
		}
		return TrinaryLogic::createMaybe();
	}

	public function isNumericString(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			$numericString = new IntersectionType([
				new StringType(),
				new AccessoryNumericStringType(),
			]);

			if ($this->subtractedType->isSuperTypeOf($numericString)->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isDecimalIntegerString(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			$decimalIntegerString = new IntersectionType([
				new StringType(),
				new AccessoryDecimalIntegerStringType(),
			]);

			if ($this->subtractedType->isSuperTypeOf($decimalIntegerString)->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isNonEmptyString(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			$nonEmptyString = new IntersectionType([
				new StringType(),
				new AccessoryNonEmptyStringType(),
			]);

			if ($this->subtractedType->isSuperTypeOf($nonEmptyString)->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isNonFalsyString(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			$nonFalsyString = new IntersectionType([
				new StringType(),
				new AccessoryNonFalsyStringType(),
			]);

			if ($this->subtractedType->isSuperTypeOf($nonFalsyString)->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isLiteralString(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			$literalString = new IntersectionType([
				new StringType(),
				new AccessoryLiteralStringType(),
			]);

			if ($this->subtractedType->isSuperTypeOf($literalString)->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function getStringRefinement(): ?int
	{
		return null;
	}

	public function isLowercaseString(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			$lowercaseString = new IntersectionType([
				new StringType(),
				new AccessoryLowercaseStringType(),
			]);

			if ($this->subtractedType->isSuperTypeOf($lowercaseString)->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isUppercaseString(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			$uppercaseString = new IntersectionType([
				new StringType(),
				new AccessoryUppercaseStringType(),
			]);

			if ($this->subtractedType->isSuperTypeOf($uppercaseString)->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isClassString(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new StringType())->yes()) {
				return TrinaryLogic::createNo();
			}
			if ($this->subtractedType->isSuperTypeOf(new ClassStringType())->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function getClassStringObjectType(): Type
	{
		if (!$this->isClassString()->no()) {
			return new ObjectWithoutClassType();
		}

		return new ErrorType();
	}

	public function getObjectTypeOrClassStringObjectType(): Type
	{
		$objectOrClass = new UnionType([
			new ObjectWithoutClassType(),
			new ClassStringType(),
		]);
		if (!$this->isSuperTypeOf($objectOrClass)->no()) {
			return new ObjectWithoutClassType();
		}

		return new ErrorType();
	}

	public function isVoid(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new VoidType())->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function isScalar(): TrinaryLogic
	{
		if ($this->subtractedType !== null) {
			if ($this->subtractedType->isSuperTypeOf(new UnionType([new BooleanType(), new FloatType(), new IntegerType(), new StringType()]))->yes()) {
				return TrinaryLogic::createNo();
			}
		}

		return TrinaryLogic::createMaybe();
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		return new BooleanType();
	}

	public function tryRemove(Type $typeToRemove): ?Type
	{
		// mixed is the top type, so removal is exactly the subtraction - also
		// when an earlier subtraction already lowered isSuperTypeOf() from yes
		// to maybe, which used to give up and remove nothing at all
		if ($this->isSuperTypeOf($typeToRemove)->no()) {
			return null;
		}

		return $this->subtract($typeToRemove);
	}

	public function arithmeticPower(Type $exponent, PhpVersion $phpVersion): Type
	{
		return new BenevolentUnionType([
			new FloatType(),
			new IntegerType(),
		]);
	}

	public function getFiniteTypes(): array
	{
		return [];
	}

	public function toPhpDocNode(): TypeNode
	{
		return new IdentifierTypeNode('mixed');
	}

	public function toNativePhpTypeNode(NativeTypePosition $position)
	{
		if (!$this->isExplicitMixed || !$position->isMixedAllowed()) {
			return null;
		}

		return new Identifier('mixed');
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		return false;
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		return false;
	}

	public function toValueSet(): ValueSet
	{
		return ValueSet::createUnknown($this);
	}

}
