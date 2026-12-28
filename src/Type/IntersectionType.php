<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Internal\CombinationsHelper;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\Callables\CallableParametersAcceptor;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\Dummy\DummyClassConstantReflection;
use PHPStan\Reflection\Dummy\DummyMethodReflection;
use PHPStan\Reflection\Dummy\DummyPropertyReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\MissingConstantFromReflectionException;
use PHPStan\Reflection\MissingMethodFromReflectionException;
use PHPStan\Reflection\MissingPropertyFromReflectionException;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\TrivialParametersAcceptor;
use PHPStan\Reflection\Type\IntersectionTypeUnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\IntersectionTypeUnresolvedPropertyPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedPropertyPrototypeReflection;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\AccessoryDecimalIntegerStringType;
use PHPStan\Type\Accessory\AccessoryLiteralStringType;
use PHPStan\Type\Accessory\AccessoryLowercaseStringType;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\Accessory\AccessoryNumericStringType;
use PHPStan\Type\Accessory\AccessoryType;
use PHPStan\Type\Accessory\AccessoryUppercaseStringType;
use PHPStan\Type\Accessory\HasOffsetType;
use PHPStan\Type\Accessory\HasOffsetValueType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\Generic\TemplateArrayType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Traits\NonGeneralizableTypeTrait;
use PHPStan\Type\Traits\NonRemoveableTypeTrait;
use PHPStan\Type\Traits\OperatorTypeTrait;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_map;
use function array_shift;
use function array_unique;
use function array_values;
use function count;
use function get_class;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function ksort;
use function spl_object_id;
use function sprintf;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function substr;
use function usort;
use const PHP_INT_MAX;

/** @api */
#[InstanceofDeprecated]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/IntersectionType.cpp')]
class IntersectionType implements CompoundType
{

	use NonRemoveableTypeTrait;
	use NonGeneralizableTypeTrait;
	use OperatorTypeTrait;

	/**
	 * Sorting must not reorder $types: describe() sorts for readability, but $types is the
	 * type's value — getTypes() exposes it and callers merge array shapes in that order. It
	 * used to be sorted in place, so describing a union permanently changed what getTypes()
	 * returned, making an immutable value object's observable state depend on what had been
	 * called on it before.
	 *
	 * @var list<Type>|null
	 */
	private ?array $sortedTypesCache = null;

	private ?TrinaryLogic $isBoolean = null;

	private ?TrinaryLogic $isFloat = null;

	private ?TrinaryLogic $isInteger = null;

	private ?TrinaryLogic $isString = null;

	private ?TrinaryLogic $isArray = null;

	private ?TrinaryLogic $isList = null;

	private ?TrinaryLogic $isConstantArray = null;

	private ?TrinaryLogic $isOversizedArray = null;

	private ?TrinaryLogic $isOffsetAccessible = null;

	private ?TrinaryLogic $isIterableAtLeastOnce = null;

	private ?TrinaryLogic $isConstantScalarValue = null;

	private ?TrinaryLogic $isCallable = null;

	/** @var array<string, Type> */
	private array $cachedGetOffsetValueType = [];

	/** @var array<string, TrinaryLogic> */
	private array $cachedHasOffsetValueType = [];

	/** @var array<int, string> */
	private array $cachedDescriptions = [];

	/** @var array<string, ExtendedMethodReflection> */
	private array $methodCache = [];

	/** see ValueDependencyCollector::getContext() */
	private ?int $methodCacheContext = null;

	private ?bool $remembersMethods = null;

	/**
	 * @api
	 * @param list<Type> $types
	 */
	public function __construct(private array $types)
	{
		if (count($types) < 2) {
			throw new ShouldNotHappenException(sprintf(
				'Cannot create %s with: %s',
				self::class,
				implode(', ', array_map(static fn (Type $type): string => $type->describe(VerbosityLevel::value()), $types)),
			));
		}
	}

	/** @var array<int, Type> */
	private array $generalizedTypes = [];

	/** @var array<int, IsSuperTypeOfResult> */
	private array $superTypeOfMixedResults = [];

	public function generalize(GeneralizePrecision $precision): Type
	{
		// Immutable, so it generalizes the same way every time - remembered
		// because a member shared by several nested types is otherwise
		// generalized once per path leading to it (see ConstantArrayType::generalize()).
		return $this->generalizedTypes[spl_object_id($precision)] ??= $this->traverse(static fn (Type $type) => $type->generalize($precision));
	}

	/**
	 * @return list<Type>
	 */
	public function getTypes(): array
	{
		return $this->types;
	}

	/**
	 * @return list<Type>
	 */
	private function getSortedTypes(): array
	{
		return $this->sortedTypesCache ??= UnionTypeHelper::sortTypes($this->types);
	}

	public function inferTemplateTypesOn(Type $templateType): TemplateTypeMap
	{
		$types = TemplateTypeMap::createEmpty();

		foreach ($this->types as $type) {
			$types = $types->intersect($templateType->inferTemplateTypes($type));
		}

		return $types;
	}

	public function getReferencedClasses(): array
	{
		$classes = [];
		foreach ($this->types as $type) {
			foreach ($type->getReferencedClasses() as $className) {
				$classes[] = $className;
			}
		}

		return $classes;
	}

	public function getObjectClassNames(): array
	{
		$objectClassNames = [];
		foreach ($this->types as $type) {
			$innerObjectClassNames = $type->getObjectClassNames();
			foreach ($innerObjectClassNames as $innerObjectClassName) {
				$objectClassNames[] = $innerObjectClassName;
			}
		}

		return array_values(array_unique($objectClassNames));
	}

	public function getObjectClassReflections(): array
	{
		$reflections = [];
		foreach ($this->types as $type) {
			foreach ($type->getObjectClassReflections() as $reflection) {
				$reflections[] = $reflection;
			}
		}

		return $reflections;
	}

	public function getArrays(): array
	{
		$arrays = [];
		foreach ($this->types as $type) {
			foreach ($type->getArrays() as $array) {
				$arrays[] = $array;
			}
		}

		return $arrays;
	}

	public function getConstantArrays(): array
	{
		if ($this->isCallable()->yes() && $this->isArray()->yes()) {
			$builder = ConstantArrayTypeBuilder::createEmpty();
			$zero = new ConstantIntegerType(0);
			$builder->setOffsetValueType(
				$zero,
				$this->getOffsetValueType($zero),
			);
			$one = new ConstantIntegerType(1);
			$builder->setOffsetValueType(
				$one,
				$this->getOffsetValueType($one),
			);
			$constantArray = $builder->getArray();
			if (!$constantArray instanceof ConstantArrayType) {
				throw new ShouldNotHappenException();
			}

			return [$builder->getArray()];
		}

		$constantArrays = [];
		foreach ($this->types as $type) {
			foreach ($type->getConstantArrays() as $constantArray) {
				$constantArrays[] = $constantArray;
			}
		}

		return $constantArrays;
	}

	public function getConstantStrings(): array
	{
		$strings = [];
		foreach ($this->types as $type) {
			foreach ($type->getConstantStrings() as $string) {
				$strings[] = $string;
			}
		}

		return $strings;
	}

	public function accepts(Type $otherType, bool $strictTypes): AcceptsResult
	{
		$result = AcceptsResult::createYes();
		foreach ($this->types as $type) {
			$result = $result->and($type->accepts($otherType, $strictTypes));
		}

		if (!$result->yes()) {
			$isList = $otherType->isList();
			$reasons = $result->reasons;
			// most answers gain no reason, and the recommended level walks both types
			$verbosity = null;
			if ($this->isList()->yes() && !$isList->yes()) {
				$verbosity = VerbosityLevel::getRecommendedLevelByType($this, $otherType);
				$reasons[] = sprintf(
					'%s %s a list.',
					$otherType->describe($verbosity),
					$isList->no() ? 'is not' : 'might not be',
				);
			}

			$isNonEmpty = $otherType->isIterableAtLeastOnce();
			if ($this->isIterableAtLeastOnce()->yes() && !$isNonEmpty->yes()) {
				$verbosity ??= VerbosityLevel::getRecommendedLevelByType($this, $otherType);
				$reasons[] = sprintf(
					'%s %s empty.',
					$otherType->describe($verbosity),
					$isNonEmpty->no() ? 'is' : 'might be',
				);
			}

			if (count($reasons) > 0) {
				return new AcceptsResult($result->result, $reasons);
			}
		}

		return $result;
	}

	public function isSuperTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		if ($otherType instanceof IntersectionType && $this->equals($otherType)) {
			return IsSuperTypeOfResult::createYes();
		}

		if ($otherType instanceof NeverType) {
			return IsSuperTypeOfResult::createYes();
		}

		if (get_class($otherType) === MixedType::class && $otherType->getSubtractedType() === null) {
			// Immutable, so it compares to plain mixed the same way every time -
			// remembered because comparing to mixed walks every nested member,
			// and a member shared by several nested types (e.g. a snapshot of
			// an array stored in it at every nesting level) is otherwise
			// walked once per path leading to it.
			return $this->superTypeOfMixedResults[(int) $otherType->isExplicitMixed()] ??= IsSuperTypeOfResult::createYes()->and(...array_map(static fn (Type $innerType) => $innerType->isSuperTypeOf($otherType), $this->types));
		}

		return IsSuperTypeOfResult::createYes()->and(...array_map(static fn (Type $innerType) => $innerType->isSuperTypeOf($otherType), $this->types));
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		if (($otherType instanceof self || $otherType instanceof UnionType) && !$otherType instanceof TemplateType) {
			return $otherType->isSuperTypeOf($this);
		}

		$result = IsSuperTypeOfResult::lazyMaxMin(
			$this->types,
			static fn (Type $innerType) => $otherType->isSuperTypeOf($innerType),
		);

		if (
			!$result->no()
			&& $this->isOversizedArray()->yes()
			&& !$otherType->isIterableAtLeastOnce()->no()
		) {
			return IsSuperTypeOfResult::createYes();
		}

		return $result;
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		$result = AcceptsResult::lazyMaxMin(
			$this->types,
			static fn (Type $innerType) => $acceptingType->accepts($innerType, $strictTypes),
		);

		// lazyMaxMin can short-circuit to Yes when array<mixed> (inside e.g. array&callable
		// or array&hasOffsetValue) is accepted by a specific array type like array<int>,
		// because MixedType::isAcceptedBy() always returns Yes. The isSuperTypeOf check
		// considers the intersection holistically and catches these false positives.
		if ($result->yes()) {
			$isSuperType = $acceptingType->isSuperTypeOf($this);
			if ($isSuperType->no()) {
				return $isSuperType->toAcceptsResult();
			}

			// A TemplateType member accepts eagerly, so lazyMaxMin's Yes may come solely from it.
			// A Maybe from the holistic isSuperTypeOf means no member is a definite subtype, so
			// when a TemplateType member forced the eager Yes, that Yes is untrustworthy - trust the Maybe.
			// Only distrust when a TemplateType member itself accepts with Yes; if it accepts with Maybe,
			// the eager Yes came from a non-template member and reflects a genuine (object-level) match.
			if ($isSuperType->maybe()) {
				foreach ($this->types as $innerType) {
					if ($innerType instanceof TemplateType && $acceptingType->accepts($innerType, $strictTypes)->yes()) {
						return $isSuperType->toAcceptsResult();
					}
				}
			}
		}

		if ($this->isOversizedArray()->yes()) {
			if (!$result->no()) {
				return AcceptsResult::createYes();
			}
		}

		return $result;
	}

	public function equals(Type $type): bool
	{
		if (!$type instanceof static) {
			return false;
		}

		if (count($this->types) !== count($type->types)) {
			return false;
		}

		$otherTypes = $type->types;
		foreach ($this->types as $innerType) {
			$match = false;
			foreach ($otherTypes as $i => $otherType) {
				if (!$innerType->equals($otherType)) {
					continue;
				}

				$match = true;
				unset($otherTypes[$i]);
				break;
			}

			if (!$match) {
				return false;
			}
		}

		return count($otherTypes) === 0;
	}

	public function describe(VerbosityLevel $level): string
	{
		if (isset($this->cachedDescriptions[$level->getLevelValue()])) {
			return $this->cachedDescriptions[$level->getLevelValue()];
		}

		return $this->cachedDescriptions[$level->getLevelValue()] = $level->handle(
			fn (): string => $this->describeType($level),
			fn (): string => $this->describeItself($level, true),
			fn (): string => $this->describeItself($level, false),
		);
	}

	private function describeType(VerbosityLevel $level): string
	{
		$typeNames = [];
		$isList = $this->isList()->yes();
		$valueType = null;
		foreach ($this->getSortedTypes() as $type) {
			if ($isList) {
				if ($type instanceof ArrayType || $type instanceof ConstantArrayType) {
					$valueType = $type->getIterableValueType();
					continue;
				}
				if ($type instanceof NonEmptyArrayType) {
					continue;
				}
			}
			if ($type instanceof AccessoryType) {
				continue;
			}
			$typeNames[] = $type->generalize(GeneralizePrecision::lessSpecific())->describe($level);
		}

		if ($isList) {
			$isMixedValueType = MixedType::isBareMixed($valueType, $level) && !$valueType->isExplicitMixed();
			$innerType = '';
			if ($valueType !== null && !$isMixedValueType) {
				$innerType = sprintf('<%s>', $valueType->describe($level));
			}

			$typeNames[] = 'list' . $innerType;
		}

		usort($typeNames, static function ($a, $b) {
			$cmp = strcasecmp($a, $b);
			if ($cmp !== 0) {
				return $cmp;
			}

			return $a <=> $b;
		});

		return implode('&', $typeNames);
	}

	private function describeItself(VerbosityLevel $level, bool $skipAccessoryTypes): string
	{
		$baseTypes = [];
		$typesToDescribe = [];
		$skipTypeNames = [];

		$nonEmptyStr = false;
		$nonFalsyStr = false;
		$isList = $this->isList()->yes();
		$isArray = $this->isArray()->yes();
		$isNonEmptyArray = $this->isIterableAtLeastOnce()->yes();
		// When a TemplateArrayType, a RecursiveType or a reference to one carries the array refinement,
		// we describe it via its own describe() (e.g. "T of array") rather than
		// collapsing it into a generic `array<...>` prefix. In that case the
		// `NonEmptyArrayType` and `AccessoryArrayListType` markers must
		// describe themselves explicitly — they cannot be absorbed into a
		// non-existent `non-empty-array` prefix.
		$hasTemplateArray = false;
		if ($isArray || $isList) {
			foreach ($this->types as $type) {
				if ($type instanceof TemplateArrayType || $type instanceof RecursiveType || $type instanceof RecursiveTypeReference) {
					$hasTemplateArray = true;
					break;
				}
			}
		}
		$describedTypes = [];
		foreach ($this->getSortedTypes() as $i => $type) {
			if ($type instanceof AccessoryNonEmptyStringType
				|| $type instanceof AccessoryLiteralStringType
				|| $type instanceof AccessoryNumericStringType
				|| $type instanceof AccessoryNonFalsyStringType
				|| $type instanceof AccessoryLowercaseStringType
				|| $type instanceof AccessoryUppercaseStringType
				|| $type instanceof AccessoryDecimalIntegerStringType
			) {
				if (
					($type instanceof AccessoryLowercaseStringType || $type instanceof AccessoryUppercaseStringType)
					&& !$level->isPrecise()
					&& !$level->isCache()
				) {
					continue;
				}
				if ($type instanceof AccessoryNonFalsyStringType) {
					$nonFalsyStr = true;
				}
				if ($type instanceof AccessoryNonEmptyStringType) {
					$nonEmptyStr = true;
				}
				if ($nonEmptyStr && $nonFalsyStr) {
					// prevent redundant 'non-empty-string&non-falsy-string'
					foreach ($typesToDescribe as $key => $typeToDescribe) {
						if (!($typeToDescribe instanceof AccessoryNonEmptyStringType)) {
							continue;
						}

						unset($typesToDescribe[$key]);
					}
				}

				$typesToDescribe[$i] = $type;
				$skipTypeNames[] = 'string';
				continue;
			}
			if ($isList || $isArray) {
				if ($type instanceof TemplateArrayType) {
					// Preserve the template's own describe (e.g. "T of array")
					// instead of collapsing it to a generic array shape — the
					// other intersection members already carry the array
					// refinement.
					$describedTypes[$i] = $type->describe($level);
					continue;
				}
				if ($type instanceof ArrayType && !$isList && $type->getKeyTemplate() !== null) {
					// array<K of 'a'|'b', V> keeps declaring its template
					$description = $type->describe($level);
					$describedTypes[$i] = $isNonEmptyArray && str_starts_with($description, 'array<') ? 'non-empty-' . $description : $description;
					continue;
				}
				if ($type instanceof ArrayType) {
					$keyType = $type->getKeyType();
					$valueType = $type->getItemType();
					if ($isList) {
						$isMixedValueType = MixedType::isBareMixed($valueType, $level) && !$valueType->isExplicitMixed();
						$valueTypeDescription = '';
						if (
							$level->isCache()
							&& !($keyType instanceof IntegerRangeType && $keyType->getMin() === 0 && $keyType->getMax() === null)
						) {
							// the cache key of list<X> with fewer keys than int<0, max>, as array<0|1, X>&list
							$valueTypeDescription = sprintf('<%s, %s>', $keyType->describe($level), $valueType->describe($level));
						} elseif (!$isMixedValueType) {
							$valueTypeDescription = sprintf('<%s>', $valueType->describe($level));
						}

						$describedTypes[$i] = ($isNonEmptyArray ? 'non-empty-list' : 'list') . $valueTypeDescription;
					} else {
						$isMixedKeyType = MixedType::isBareMixed($keyType, $level) && !$keyType->isExplicitMixed();
						$isMixedValueType = MixedType::isBareMixed($valueType, $level) && !$valueType->isExplicitMixed();
						$typeDescription = '';
						if (!$isMixedKeyType) {
							$typeDescription = sprintf('<%s, %s>', $keyType->describe($level), $valueType->describe($level));
						} elseif (!$isMixedValueType) {
							$typeDescription = sprintf('<%s>', $valueType->describe($level));
						}

						$describedTypes[$i] = ($isNonEmptyArray ? 'non-empty-array' : 'array') . $typeDescription;
					}
					continue;
				} elseif ($type instanceof ConstantArrayType) {
					$description = $type->describe($level);
					$kind = str_starts_with($description, 'list') ? 'list' : 'array';
					$descriptionWithoutKind = substr($description, strlen($kind));
					$begin = $isList ? 'list' : 'array';
					if ($isNonEmptyArray && !$type->isIterableAtLeastOnce()->yes()) {
						$begin = 'non-empty-' . $begin;
					}

					$describedTypes[$i] = $begin . $descriptionWithoutKind;
					continue;
				}
				if ($type instanceof NonEmptyArrayType || $type instanceof AccessoryArrayListType) {
					if ($hasTemplateArray) {
						$describedTypes[$i] = $type->describe($level);
					}
					continue;
				}
			}

			if ($type instanceof CallableType && $type->isCommonCallable()) {
				$typesToDescribe[$i] = $type;
				$skipTypeNames[] = 'object';
				$skipTypeNames[] = 'string';
				continue;
			}

			if (!$type instanceof AccessoryType) {
				$baseTypes[$i] = $type;
				continue;
			}

			if ($skipAccessoryTypes) {
				continue;
			}

			$typesToDescribe[$i] = $type;
		}

		foreach ($baseTypes as $i => $type) {
			$typeDescription = $type->describe($level);

			if (in_array($typeDescription, ['object', 'string'], true) && in_array($typeDescription, $skipTypeNames, true)) {
				foreach ($typesToDescribe as $j => $typeToDescribe) {
					if ($typeToDescribe instanceof CallableType && $typeToDescribe->isCommonCallable()) {
						$describedTypes[$i] = 'callable-' . $typeDescription;
						unset($typesToDescribe[$j]);
						continue 2;
					}
				}
			}

			if (in_array($typeDescription, $skipTypeNames, true)) {
				continue;
			}

			$describedTypes[$i] = $type->describe($level);
		}

		foreach ($typesToDescribe as $i => $typeToDescribe) {
			$describedTypes[$i] = $typeToDescribe->describe($level);
		}

		ksort($describedTypes);

		return implode('&', $describedTypes);
	}

	public function getTemplateType(string $ancestorClassName, string $templateTypeName): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getTemplateType($ancestorClassName, $templateTypeName));
	}

	public function isObject(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isObject());
	}

	public function getClassStringType(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getClassStringType());
	}

	public function isEnum(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isEnum());
	}

	public function canAccessProperties(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->canAccessProperties());
	}

	public function hasProperty(string $propertyName): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->hasProperty($propertyName));
	}

	public function getProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getUnresolvedPropertyPrototype($propertyName, $scope)->getTransformedProperty();
	}

	public function getUnresolvedPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		$propertyPrototypes = [];
		foreach ($this->types as $type) {
			if (!$type->hasProperty($propertyName)->yes()) {
				continue;
			}

			$propertyPrototypes[] = $type->getUnresolvedPropertyPrototype($propertyName, $scope)->withFechedOnType($this);
		}

		return $this->createUnresolvedPropertyPrototype($propertyName, $propertyPrototypes);
	}

	public function hasInstanceProperty(string $propertyName): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->hasInstanceProperty($propertyName));
	}

	public function getInstanceProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getUnresolvedInstancePropertyPrototype($propertyName, $scope)->getTransformedProperty();
	}

	public function getUnresolvedInstancePropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		$propertyPrototypes = [];
		foreach ($this->types as $type) {
			if (!$type->hasInstanceProperty($propertyName)->yes()) {
				continue;
			}

			$propertyPrototypes[] = $type->getUnresolvedInstancePropertyPrototype($propertyName, $scope)->withFechedOnType($this);
		}

		return $this->createUnresolvedPropertyPrototype($propertyName, $propertyPrototypes);
	}

	public function hasStaticProperty(string $propertyName): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->hasStaticProperty($propertyName));
	}

	public function getStaticProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getUnresolvedStaticPropertyPrototype($propertyName, $scope)->getTransformedProperty();
	}

	public function getUnresolvedStaticPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		$propertyPrototypes = [];
		foreach ($this->types as $type) {
			if (!$type->hasStaticProperty($propertyName)->yes()) {
				continue;
			}

			$propertyPrototypes[] = $type->getUnresolvedStaticPropertyPrototype($propertyName, $scope)->withFechedOnType($this);
		}

		return $this->createUnresolvedPropertyPrototype($propertyName, $propertyPrototypes);
	}

	/**
	 * @param list<UnresolvedPropertyPrototypeReflection> $propertyPrototypes
	 */
	private function createUnresolvedPropertyPrototype(string $propertyName, array $propertyPrototypes): UnresolvedPropertyPrototypeReflection
	{
		// a member like T of mixed has every property only as a placeholder,
		// it must not override the property declared by another member
		$declaredPropertyPrototypes = array_values(array_filter(
			$propertyPrototypes,
			static fn (UnresolvedPropertyPrototypeReflection $prototype): bool => !$prototype->getNakedProperty() instanceof DummyPropertyReflection,
		));
		if (count($declaredPropertyPrototypes) > 0) {
			$propertyPrototypes = $declaredPropertyPrototypes;
		}

		$propertiesCount = count($propertyPrototypes);
		if ($propertiesCount === 0) {
			throw new MissingPropertyFromReflectionException($this->describe(VerbosityLevel::typeOnly()), $propertyName);
		}

		if ($propertiesCount === 1) {
			return $propertyPrototypes[0];
		}

		return new IntersectionTypeUnresolvedPropertyPrototypeReflection($propertyPrototypes);
	}

	public function canCallMethods(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->canCallMethods());
	}

	public function hasMethod(string $methodName): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->hasMethod($methodName));
	}

	public function getMethod(string $methodName, ClassMemberAccessAnswerer $scope): ExtendedMethodReflection
	{
		$this->remembersMethods ??= ScopeClassMethods::compoundDependsOnlyOnClass($this);
		if (!$this->remembersMethods) {
			return $this->getUnresolvedMethodPrototype($methodName, $scope)->getTransformedMethod();
		}

		$context = ValueDependencyCollector::getContext();
		if ($this->methodCacheContext !== $context) {
			// what the method depends on is recorded only when it is asked for again
			$this->methodCacheContext = $context;
			$this->methodCache = [];
		}

		$key = $methodName;
		if ($scope->isInClass()) {
			$key = sprintf('%s-%s', $key, $scope->getClassReflection()->getCacheKey());
		}
		return $this->methodCache[$key] ??= $this->getUnresolvedMethodPrototype($methodName, $scope)->getTransformedMethod();
	}

	public function getUnresolvedMethodPrototype(string $methodName, ClassMemberAccessAnswerer $scope): UnresolvedMethodPrototypeReflection
	{
		// a member like T of mixed has every method only as a placeholder, and
		// an interface with @phpstan-require-extends borrows the method of the
		// class it requires, resolved against that class instead of this type;
		// neither must override the method of a member that declares or inherits it
		$declaredMethodPrototypes = [];
		$borrowedMethodPrototypes = [];
		$placeholderMethodPrototypes = [];
		foreach ($this->types as $type) {
			if (!$type->hasMethod($methodName)->yes()) {
				continue;
			}

			$prototype = $type->getUnresolvedMethodPrototype($methodName, $scope)->withCalledOnType($this);
			$nakedMethod = $prototype->getNakedMethod();
			if ($nakedMethod instanceof DummyMethodReflection) {
				$placeholderMethodPrototypes[] = $prototype;
				continue;
			}

			$classReflections = $type->getObjectClassReflections();
			$declaringClassName = $nakedMethod->getDeclaringClass()->getName();
			$isBorrowed = count($classReflections) > 0;
			foreach ($classReflections as $classReflection) {
				if ($classReflection->is($declaringClassName)) {
					$isBorrowed = false;
					break;
				}
			}

			if ($isBorrowed) {
				$borrowedMethodPrototypes[] = $prototype;
			} else {
				$declaredMethodPrototypes[] = $prototype;
			}
		}

		if (count($declaredMethodPrototypes) > 0) {
			$methodPrototypes = $declaredMethodPrototypes;
		} elseif (count($borrowedMethodPrototypes) > 0) {
			$methodPrototypes = $borrowedMethodPrototypes;
		} else {
			$methodPrototypes = $placeholderMethodPrototypes;
		}

		$methodsCount = count($methodPrototypes);
		if ($methodsCount === 0) {
			throw new MissingMethodFromReflectionException($this->describe(VerbosityLevel::typeOnly()), $methodName);
		}

		if ($methodsCount === 1) {
			return $methodPrototypes[0];
		}

		return new IntersectionTypeUnresolvedMethodPrototypeReflection($methodName, $methodPrototypes);
	}

	public function canAccessConstants(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->canAccessConstants());
	}

	public function hasConstant(string $constantName): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->hasConstant($constantName));
	}

	public function getConstant(string $constantName): ClassConstantReflection
	{
		$dummyConstant = null;
		foreach ($this->types as $type) {
			if (!$type->hasConstant($constantName)->yes()) {
				continue;
			}

			$constant = $type->getConstant($constantName);

			// a member like T of mixed has every constant only as a placeholder,
			// it must not override the constant declared by another member
			if ($constant instanceof DummyClassConstantReflection) {
				$dummyConstant ??= $constant;
				continue;
			}

			return $constant;
		}

		if ($dummyConstant !== null) {
			return $dummyConstant;
		}

		throw new MissingConstantFromReflectionException($this->describe(VerbosityLevel::typeOnly()), $constantName);
	}

	public function isIterable(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isIterable());
	}

	public function isIterableAtLeastOnce(): TrinaryLogic
	{
		return $this->isIterableAtLeastOnce ??= $this->isCallable()->yes() && $this->isArray()->yes()
			? TrinaryLogic::createYes()
			: $this->intersectResults(
				static fn (Type $type): TrinaryLogic => $type->isIterableAtLeastOnce(),
				static fn (Type $type): bool => !$type->isIterable()->no(),
			);
	}

	public function getArraySize(): Type
	{
		if ($this->isCallable()->yes() && $this->isArray()->yes()) {
			return new ConstantIntegerType(2);
		}

		$arraySize = $this->intersectTypes(static fn (Type $type): Type => $type->getArraySize());

		$knownOffsets = [];
		foreach ($this->types as $type) {
			if (!($type instanceof HasOffsetValueType) && !($type instanceof HasOffsetType)) {
				continue;
			}

			$knownOffsets[$type->getOffsetType()->getValue()] = true;
		}

		if ($this->isList()->yes() && $this->isIterableAtLeastOnce()->yes()) {
			$knownOffsets[0] = true;
		}

		if ($knownOffsets !== []) {
			return TypeCombinator::intersect($arraySize, IntegerRangeType::fromInterval(count($knownOffsets), null));
		}

		return $arraySize;
	}

	public function getIterableKeyType(): Type
	{
		if ($this->isCallable()->yes() && $this->isArray()->yes()) {
			return new UnionType([new ConstantIntegerType(0), new ConstantIntegerType(1)]);
		}
		return $this->intersectTypes(static fn (Type $type): Type => $type->getIterableKeyType());
	}

	public function getFirstIterableKeyType(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getFirstIterableKeyType());
	}

	public function getLastIterableKeyType(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getLastIterableKeyType());
	}

	public function getIterableValueType(): Type
	{
		$result = $this->intersectTypes(static fn (Type $type): Type => $type->getIterableValueType());
		if ($this->isCallable()->yes() && $this->isArray()->yes()) {
			return TypeCombinator::intersect(
				$result,
				new UnionType([
					new ObjectWithoutClassType(),
					new IntersectionType([new StringType(), new AccessoryNonFalsyStringType()]),
				]),
			);
		}
		return $result;
	}

	public function getFirstIterableValueType(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getFirstIterableValueType());
	}

	public function getLastIterableValueType(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getLastIterableValueType());
	}

	public function isArray(): TrinaryLogic
	{
		return $this->isArray ??= $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isArray());
	}

	public function isConstantArray(): TrinaryLogic
	{
		return $this->isConstantArray ??= $this->isCallable()->yes() && $this->isArray()->yes()
			? TrinaryLogic::createYes()
			: $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isConstantArray());
	}

	public function isOversizedArray(): TrinaryLogic
	{
		return $this->isOversizedArray ??= $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isOversizedArray());
	}

	public function isList(): TrinaryLogic
	{
		return $this->isList ??= $this->isCallable()->yes() && $this->isArray()->yes()
			? TrinaryLogic::createYes()
			: $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isList());
	}

	public function isString(): TrinaryLogic
	{
		return $this->isString ??= $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isString());
	}

	public function isNumericString(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isNumericString());
	}

	public function isDecimalIntegerString(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isDecimalIntegerString());
	}

	public function isNonEmptyString(): TrinaryLogic
	{
		if ($this->isCallable()->yes() && $this->isString()->yes()) {
			return TrinaryLogic::createYes();
		}
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isNonEmptyString());
	}

	public function isNonFalsyString(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isNonFalsyString());
	}

	public function isLiteralString(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isLiteralString());
	}

	public function getStringRefinement(): ?int
	{
		$cells = StringRefinement::ALL;
		foreach ($this->types as $type) {
			$typeCells = $type->getStringRefinement();
			if ($typeCells === null) {
				return null;
			}
			$cells &= $typeCells;
		}

		return $cells;
	}

	public function isLowercaseString(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isLowercaseString());
	}

	public function isUppercaseString(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isUppercaseString());
	}

	public function isClassString(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isClassString());
	}

	public function getClassStringObjectType(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getClassStringObjectType());
	}

	public function getObjectTypeOrClassStringObjectType(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getObjectTypeOrClassStringObjectType());
	}

	public function isVoid(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isScalar(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isScalar());
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		return $this->intersectResults(
			static fn (Type $innerType): TrinaryLogic => $innerType->looseCompare($type, $phpVersion)->toTrinaryLogic(),
		)->toBooleanType();
	}

	public function isOffsetAccessible(): TrinaryLogic
	{
		return $this->isOffsetAccessible ??= $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isOffsetAccessible());
	}

	public function isOffsetAccessLegal(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isOffsetAccessLegal());
	}

	public function hasOffsetValueType(Type $offsetType): TrinaryLogic
	{
		$cacheKey = $offsetType->describe(VerbosityLevel::cache());
		if (isset($this->cachedHasOffsetValueType[$cacheKey])) {
			return $this->cachedHasOffsetValueType[$cacheKey];
		}
		return $this->cachedHasOffsetValueType[$cacheKey] = $this->doHasOffsetValueType($offsetType);
	}

	private function doHasOffsetValueType(Type $offsetType): TrinaryLogic
	{
		if ($this->isCallable()->yes() && $this->isArray()->yes()) {
			$arrayKeyOffsetType = $offsetType->toArrayKey();
			$callableArrayOffsetType = new UnionType([new ConstantIntegerType(0), new ConstantIntegerType(1)]);

			return $callableArrayOffsetType->isSuperTypeOf($arrayKeyOffsetType)->result;
		}

		if ($this->isList()->yes()) {
			$arrayKeyOffsetType = $offsetType->toArrayKey();

			$negative = IntegerRangeType::fromInterval(null, -1);
			if ($negative->isSuperTypeOf($arrayKeyOffsetType)->yes()) {
				return TrinaryLogic::createNo();
			}

			$size = $this->getArraySize();
			if ($size instanceof IntegerRangeType && $size->getMin() !== null) {
				$knownOffsets = IntegerRangeType::fromInterval(0, $size->getMin() - 1);
			} elseif ($size instanceof ConstantIntegerType) {
				$knownOffsets = IntegerRangeType::fromInterval(0, $size->getValue() - 1);
			} elseif ($this->isIterableAtLeastOnce()->yes()) {
				$knownOffsets = new ConstantIntegerType(0);
			} else {
				$knownOffsets = null;
			}

			if ($knownOffsets !== null && $knownOffsets->isSuperTypeOf($arrayKeyOffsetType)->yes()) {
				return TrinaryLogic::createYes();
			}

			foreach ($this->types as $type) {
				if (!$type instanceof HasOffsetValueType && !$type instanceof HasOffsetType) {
					continue;
				}

				foreach ($type->getOffsetType()->getConstantScalarValues() as $constantScalarValue) {
					if (!is_int($constantScalarValue)) {
						continue;
					}
					if (IntegerRangeType::fromInterval(0, $constantScalarValue)->isSuperTypeOf($arrayKeyOffsetType)->yes()) {
						return TrinaryLogic::createYes();
					}
				}
			}
		}

		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->hasOffsetValueType($offsetType));
	}

	public function getOffsetValueType(Type $offsetType): Type
	{
		$cacheKey = $offsetType->describe(VerbosityLevel::cache());
		if (isset($this->cachedGetOffsetValueType[$cacheKey])) {
			return $this->cachedGetOffsetValueType[$cacheKey];
		}
		return $this->cachedGetOffsetValueType[$cacheKey] = $this->doGetOffsetValueType($offsetType);
	}

	private function doGetOffsetValueType(Type $offsetType): Type
	{
		$result = $this->intersectTypes(static fn (Type $type): Type => $type->getOffsetValueType($offsetType));
		if ($this->isOversizedArray()->yes()) {
			return TypeUtils::toBenevolentUnion($result);
		}

		if ($this->isCallable()->yes() && $this->isArray()->yes()) {
			$arrayKeyOffsetType = $offsetType->toArrayKey();
			if ((new ConstantIntegerType(0))->isSuperTypeOf($arrayKeyOffsetType)->yes()) {
				$narrowedType = new UnionType([new ClassStringType(), new ObjectWithoutClassType()]);
			} elseif ((new ConstantIntegerType(1))->isSuperTypeOf($arrayKeyOffsetType)->yes()) {
				$narrowedType = new IntersectionType([new StringType(), new AccessoryNonFalsyStringType()]);
			} else {
				$narrowedType = new UnionType([new IntersectionType([new StringType(), new AccessoryNonFalsyStringType()]), new ObjectWithoutClassType()]);
			}
			$result = TypeCombinator::intersect($result, $narrowedType);
		}

		return $result;
	}

	public function setOffsetValueType(?Type $offsetType, Type $valueType, bool $unionValues = true): Type
	{
		if ($this->isOversizedArray()->yes()) {
			return $this->intersectTypes(static function (Type $type) use ($offsetType, $valueType): Type {
				// avoid new HasOffsetValueType being intersected with oversized array
				if (!$type instanceof ArrayType) {
					return $type->setOffsetValueType($offsetType, $valueType);
				}

				if (!$offsetType instanceof ConstantStringType && !$offsetType instanceof ConstantIntegerType) {
					return $type->setOffsetValueType($offsetType, $valueType);
				}

				if (!$offsetType->isSuperTypeOf($type->getKeyType())->yes()) {
					return $type->setOffsetValueType($offsetType, $valueType);
				}

				return new IntersectionType([
					new ArrayType(
						TypeCombinator::union($type->getKeyType(), $offsetType),
						TypeCombinator::union($type->getItemType(), $valueType),
					),
					new NonEmptyArrayType(),
				]);
			});
		}

		$result = $this->intersectTypes(static fn (Type $type): Type => $type->setOffsetValueType($offsetType, $valueType));

		if (
			$offsetType !== null
			&& $this->isList()->yes()
			&& !$result->isList()->yes()
		) {
			if ($this->isIterableAtLeastOnce()->yes() && (new ConstantIntegerType(1))->isSuperTypeOf($offsetType)->yes()) {
				$result = TypeCombinator::intersect($result, new AccessoryArrayListType());
			} else {
				foreach ($this->types as $type) {
					if (!$type instanceof HasOffsetValueType && !$type instanceof HasOffsetType) {
						continue;
					}

					foreach ($type->getOffsetType()->getConstantScalarValues() as $constantScalarValue) {
						if (!is_int($constantScalarValue)) {
							continue;
						}
						// no offset exists past PHP_INT_MAX: the list may grow up to it
						$maxListOffset = $constantScalarValue < PHP_INT_MAX ? $constantScalarValue + 1 : null;
						if (IntegerRangeType::fromInterval(0, $maxListOffset)->isSuperTypeOf($offsetType)->yes()) {
							$result = TypeCombinator::intersect($result, new AccessoryArrayListType());
							break 2;
						}
					}
				}
			}
		}

		if (
			$this->isList()->yes()
			&& $offsetType !== null
			&& $offsetType->toArrayKey()->isInteger()->yes()
			&& $this->getIterableValueType()->isArray()->yes()
		) {
			$result = TypeCombinator::intersect($result, new AccessoryArrayListType());
		}

		return $result;
	}

	public function setExistingOffsetValueType(Type $offsetType, Type $valueType): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->setExistingOffsetValueType($offsetType, $valueType));
	}

	public function unsetOffset(Type $offsetType): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->unsetOffset($offsetType));
	}

	public function getKeysArrayFiltered(Type $filterValueType, TrinaryLogic $strict): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getKeysArrayFiltered($filterValueType, $strict));
	}

	public function getKeysArray(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getKeysArray());
	}

	public function getValuesArray(): Type
	{
		$cb = static fn (Type $type): Type => $type->getValuesArray();
		if ($this->isList()->yes()) {
			return $this;
		}
		return $this->intersectTypes($cb);
	}

	public function chunkArray(Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->chunkArray($lengthType, $preserveKeys));
	}

	public function fillKeysArray(Type $valueType): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->fillKeysArray($valueType));
	}

	public function flipArray(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->flipArray());
	}

	public function intersectKeyArray(Type $otherArraysType): Type
	{
		return $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->intersectKeyArray($otherArraysType));
	}

	public function popArray(): Type
	{
		if ($this->isList()->yes()) {
			// hasOffsetValue(n, T) on a list proves indices 0..n exist; popping
			// removes the highest index, so offsets up to n - 1 survive. Their
			// values are unknown - the value known at n may have been the popped one.
			$members = [];
			foreach ($this->types as $type) {
				if ($type instanceof TemplateType) {
					$members[] = $type;
					continue;
				}
				if ($type instanceof HasOffsetValueType || $type instanceof HasOffsetType) {
					$offsetType = $type->getOffsetType();
					if ($offsetType instanceof ConstantIntegerType && $offsetType->getValue() >= 1) {
						$members[] = new HasOffsetType(new ConstantIntegerType($offsetType->getValue() - 1));
					}
					continue;
				}
				$members[] = $type->popArray();
			}

			return TypeCombinator::intersect(...$members);
		}

		return $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->popArray());
	}

	public function reverseArray(TrinaryLogic $preserveKeys): Type
	{
		return $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->reverseArray($preserveKeys));
	}

	public function searchArray(Type $needleType, ?TrinaryLogic $strict = null): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->searchArray($needleType, $strict));
	}

	public function shiftArray(): Type
	{
		if ($this->isList()->yes()) {
			// shifting a list reindexes: index n's value always moves to n - 1
			$members = [];
			foreach ($this->types as $type) {
				if ($type instanceof TemplateType) {
					$members[] = $type;
					continue;
				}
				if ($type instanceof HasOffsetValueType) {
					$offsetType = $type->getOffsetType();
					if ($offsetType instanceof ConstantIntegerType && $offsetType->getValue() >= 1) {
						$members[] = new HasOffsetValueType(new ConstantIntegerType($offsetType->getValue() - 1), $type->getValueType());
					}
					continue;
				}
				if ($type instanceof HasOffsetType) {
					$offsetType = $type->getOffsetType();
					if ($offsetType instanceof ConstantIntegerType && $offsetType->getValue() >= 1) {
						$members[] = new HasOffsetType(new ConstantIntegerType($offsetType->getValue() - 1));
					}
					continue;
				}
				$members[] = $type->shiftArray();
			}

			return TypeCombinator::intersect(...$members);
		}

		return $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->shiftArray());
	}

	public function shuffleArray(): Type
	{
		$cb = static fn (Type $type): Type => $type->shuffleArray();
		if ($this->isList()->yes()) {
			return $this->intersectTypesPreserveTemplateType($cb);
		}
		return $this->intersectTypes($cb);
	}

	public function sliceArray(Type $offsetType, Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		$result = $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->sliceArray($offsetType, $lengthType, $preserveKeys));

		if (
			$this->isList()->yes()
			&& $this->isIterableAtLeastOnce()->yes()
			&& (new ConstantIntegerType(0))->isSuperTypeOf($offsetType)->yes()
			&& IntegerRangeType::fromInterval(1, null)->isSuperTypeOf($lengthType)->yes()
		) {
			$result = TypeCombinator::intersect($result, new NonEmptyArrayType());
		}

		return $result;
	}

	public function spliceArray(Type $offsetType, Type $lengthType, Type $replacementType): Type
	{
		return $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->spliceArray($offsetType, $lengthType, $replacementType));
	}

	public function truncateListToSize(Type $sizeType): Type
	{
		return $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->truncateListToSize($sizeType));
	}

	public function makeListMaybe(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->makeListMaybe());
	}

	public function mapValueType(callable $cb): Type
	{
		return $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->mapValueType($cb));
	}

	public function mapKeyType(callable $cb): Type
	{
		return $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->mapKeyType($cb));
	}

	public function makeAllArrayKeysOptional(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->makeAllArrayKeysOptional());
	}

	public function changeKeyCaseArray(?int $case): Type
	{
		return $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->changeKeyCaseArray($case));
	}

	public function filterArrayRemovingFalsey(): Type
	{
		return $this->intersectTypesPreserveTemplateType(static fn (Type $type): Type => $type->filterArrayRemovingFalsey());
	}

	public function getEnumCases(): array
	{
		$compare = [];
		foreach ($this->types as $type) {
			$oneType = [];
			foreach ($type->getEnumCases() as $enumCase) {
				$oneType[$enumCase->getClassName() . '::' . $enumCase->getEnumCaseName()] = $enumCase;
			}
			$compare[] = $oneType;
		}

		return array_values(array_intersect_key(...$compare));
	}

	public function getEnumCaseObject(): ?EnumCaseObjectType
	{
		$singleCase = null;
		foreach ($this->types as $type) {
			$caseObject = $type->getEnumCaseObject();
			if ($caseObject === null) {
				continue;
			}

			if ($singleCase !== null) {
				return null;
			}

			$singleCase = $caseObject;
		}

		return $singleCase;
	}

	public function isCallable(): TrinaryLogic
	{
		return $this->isCallable ??= $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isCallable());
	}

	public function getCallableParametersAcceptors(ClassMemberAccessAnswerer $scope): array
	{
		$yesAcceptors = [];

		foreach ($this->types as $type) {
			if (!$type->isCallable()->yes()) {
				continue;
			}
			$yesAcceptors[] = $type->getCallableParametersAcceptors($scope);
		}

		if (count($yesAcceptors) === 0) {
			if ($this->isCallable()->no()) {
				throw new ShouldNotHappenException();
			}

			return [new TrivialParametersAcceptor()];
		}

		$result = [];
		$combinations = CombinationsHelper::combinations($yesAcceptors);
		foreach ($combinations as $combination) {
			$combined = ParametersAcceptorSelector::combineAcceptors($combination);
			if (!$combined instanceof CallableParametersAcceptor) {
				throw new ShouldNotHappenException();
			}
			$result[] = $combined;
		}

		return $result;
	}

	public function isCloneable(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isCloneable());
	}

	public function isSmallerThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isSmallerThan($otherType, $phpVersion));
	}

	public function isSmallerThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isSmallerThanOrEqual($otherType, $phpVersion));
	}

	public function getKindMask(): int
	{
		$mask = TypeKind::ALL;
		foreach ($this->types as $type) {
			$mask &= $type->getKindMask();
		}

		return $mask;
	}

	public function isNull(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isNull());
	}

	public function isConstantValue(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isConstantValue());
	}

	public function isConstantScalarValue(): TrinaryLogic
	{
		return $this->isConstantScalarValue ??= $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isConstantScalarValue());
	}

	public function getConstantScalarTypes(): array
	{
		$scalarTypes = [];
		foreach ($this->types as $type) {
			foreach ($type->getConstantScalarTypes() as $scalarType) {
				$scalarTypes[] = $scalarType;
			}
		}

		return $scalarTypes;
	}

	public function getConstantScalarValues(): array
	{
		$values = [];
		foreach ($this->types as $type) {
			foreach ($type->getConstantScalarValues() as $value) {
				$values[] = $value;
			}
		}

		return $values;
	}

	public function isTrue(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isTrue());
	}

	public function isFalse(): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isFalse());
	}

	public function isBoolean(): TrinaryLogic
	{
		return $this->isBoolean ??= $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isBoolean());
	}

	public function isFloat(): TrinaryLogic
	{
		return $this->isFloat ??= $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isFloat());
	}

	public function isInteger(): TrinaryLogic
	{
		return $this->isInteger ??= $this->intersectResults(static fn (Type $type): TrinaryLogic => $type->isInteger());
	}

	public function isGreaterThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $otherType->isSmallerThan($type, $phpVersion));
	}

	public function isGreaterThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->intersectResults(static fn (Type $type): TrinaryLogic => $otherType->isSmallerThanOrEqual($type, $phpVersion));
	}

	public function getSmallerType(PhpVersion $phpVersion): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getSmallerType($phpVersion));
	}

	public function getSmallerOrEqualType(PhpVersion $phpVersion): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getSmallerOrEqualType($phpVersion));
	}

	public function getGreaterType(PhpVersion $phpVersion): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getGreaterType($phpVersion));
	}

	public function getGreaterOrEqualType(PhpVersion $phpVersion): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->getGreaterOrEqualType($phpVersion));
	}

	public function toBoolean(): BooleanType
	{
		$type = $this->intersectTypes(static fn (Type $type): BooleanType => $type->toBoolean());

		if (!$type instanceof BooleanType) {
			return new BooleanType();
		}

		return $type;
	}

	public function toNumber(): Type
	{
		$type = $this->intersectTypes(static fn (Type $type): Type => $type->toNumber());

		return $type;
	}

	public function toBitwiseNotType(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->toBitwiseNotType());
	}

	public function toGetClassResultType(): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->toGetClassResultType());
	}

	public function toClassConstantType(ReflectionProvider $reflectionProvider): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->toClassConstantType($reflectionProvider));
	}

	public function toObjectTypeForInstanceofCheck(): ClassNameToObjectTypeResult
	{
		$types = [];
		$uncertainty = false;
		foreach ($this->getTypes() as $innerType) {
			$result = $innerType->toObjectTypeForInstanceofCheck();
			$types[] = $result->type;
			if (!$result->uncertainty) {
				continue;
			}

			$uncertainty = true;
		}

		return new ClassNameToObjectTypeResult(TypeCombinator::intersect(...$types), $uncertainty);
	}

	public function toObjectTypeForIsACheck(Type $objectOrClassType, bool $allowString, bool $allowSameClass): ClassNameToObjectTypeResult
	{
		$types = [];
		$uncertainty = false;
		foreach ($this->getTypes() as $innerType) {
			$result = $innerType->toObjectTypeForIsACheck($objectOrClassType, $allowString, $allowSameClass);
			$types[] = $result->type;
			if (!$result->uncertainty) {
				continue;
			}

			$uncertainty = true;
		}

		return new ClassNameToObjectTypeResult(TypeCombinator::intersect(...$types), $uncertainty);
	}

	public function toAbsoluteNumber(): Type
	{
		$type = $this->intersectTypes(static fn (Type $type): Type => $type->toAbsoluteNumber());

		return $type;
	}

	public function toString(): Type
	{
		$type = $this->intersectTypes(static fn (Type $type): Type => $type->toString());

		return $type;
	}

	public function toInteger(): Type
	{
		$type = $this->intersectTypes(static fn (Type $type): Type => $type->toInteger());

		return $type;
	}

	public function toFloat(): Type
	{
		$type = $this->intersectTypes(static fn (Type $type): Type => $type->toFloat());

		return $type;
	}

	public function toArray(): Type
	{
		$type = $this->intersectTypes(static fn (Type $type): Type => $type->toArray());

		return $type;
	}

	public function toArrayKey(): Type
	{
		if ($this->isDecimalIntegerString()->yes()) {
			return new IntegerType();
		}

		if ($this->isNumericString()->yes()) {
			return TypeCombinator::union(
				new IntegerType(),
				$this,
			);
		}

		if ($this->isString()->yes()) {
			return $this;
		}

		return $this->intersectTypes(static fn (Type $type): Type => $type->toArrayKey());
	}

	public function toCoercedArgumentType(bool $strictTypes): Type
	{
		return $this->intersectTypes(static fn (Type $type): Type => $type->toCoercedArgumentType($strictTypes));
	}

	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
	{
		$types = TemplateTypeMap::createEmpty();

		foreach ($this->types as $type) {
			$types = $types->intersect($type->inferTemplateTypes($receivedType));
		}

		return $types;
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		$references = [];

		foreach ($this->types as $type) {
			foreach ($type->getReferencedTemplateTypes($positionVariance) as $reference) {
				$references[] = $reference;
			}
		}

		return $references;
	}

	public function traverse(callable $cb): Type
	{
		$types = [];
		$changed = false;

		foreach ($this->types as $type) {
			$newType = $cb($type);
			if ($type !== $newType) {
				$changed = true;
			}
			$types[] = $newType;
		}

		if ($changed) {
			return self::intersectOperands($types);
		}

		return $this;
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		if ($this->isArray()->yes() && $right->isArray()->yes()) {
			$changed = false;
			$newTypes = [];

			foreach ($this->types as $innerType) {
				$newKeyType = $cb($innerType->getIterableKeyType(), $right->getIterableKeyType());
				$newValueType = $cb($innerType->getIterableValueType(), $right->getIterableValueType());
				if ($newKeyType === $innerType->getIterableKeyType() && $newValueType === $innerType->getIterableValueType()) {
					$newTypes[] = $innerType;
					continue;
				}

				$changed = true;
				$newTypes[] = TypeTraverser::map($innerType, static function (Type $type, callable $traverse) use ($innerType, $newKeyType, $newValueType): Type {
					if ($type === $innerType->getIterableKeyType()) {
						return $newKeyType;
					}
					if ($type === $innerType->getIterableValueType()) {
						return $newValueType;
					}

					return $traverse($type);
				});
			}

			if (!$changed) {
				return $this;
			}

			return self::intersectOperands($newTypes);
		}

		return $this;
	}

	public function tryRemove(Type $typeToRemove): ?Type
	{
		$removedTypes = [];
		$changed = false;
		foreach ($this->types as $type) {
			$removed = TypeCombinator::remove($type, $typeToRemove);
			if (!$removed->equals($type)) {
				$changed = true;
			}
			$removedTypes[] = $removed;
		}

		// no member changed, so neither does the intersection - intersecting
		// the same members again would only re-reduce every pair of them
		if (!$changed) {
			return $this;
		}

		return self::intersectOperands($removedTypes);
	}

	public function arithmeticPower(Type $exponent, PhpVersion $phpVersion): Type
	{
		// a member that errors decides for the value; intersecting an ErrorType,
		// a MixedType, with the other members' results would hide it
		$results = [];
		foreach ($this->types as $type) {
			$result = $type->arithmeticPower($exponent, $phpVersion);
			if ($result instanceof ErrorType) {
				return $result;
			}
			$results[] = $result;
		}

		return self::intersectOperands($results);
	}

	public function getFiniteTypes(): array
	{
		$first = null;
		$others = [];
		foreach ($this->types as $type) {
			$indexed = self::indexFiniteTypes($type->getFiniteTypes());
			if ($first === null) {
				$first = $indexed;
				continue;
			}

			$others[] = $indexed;
		}

		if ($first === null) {
			return [];
		}

		$result = [];
		foreach ($first as $key => $finiteType) {
			foreach ($others as $other) {
				if (is_string($key) ? !array_key_exists($key, $other) : !self::hasFiniteType($other, null, $finiteType)) {
					continue 2;
				}
			}

			$result[] = $finiteType;
		}

		if (count($result) > InitializerExprTypeResolver::CALCULATE_SCALARS_LIMIT) {
			return [];
		}

		return $result;
	}

	/**
	 * The finite types of one member, one per value, in their order: keyed by
	 * FiniteTypeSet::key(), which never keys by a number, and the values it
	 * does not key (floats, constant arrays) by a list position, deduplicated
	 * by equals().
	 *
	 * @param list<Type> $finiteTypes
	 * @return array<int|string, Type>
	 */
	private static function indexFiniteTypes(array $finiteTypes): array
	{
		$indexed = [];
		foreach ($finiteTypes as $finiteType) {
			$key = FiniteTypeSet::key($finiteType);
			if ($key !== null) {
				$indexed[$key] = $finiteType;
				continue;
			}

			foreach ($indexed as $existingKey => $existing) {
				if (is_int($existingKey) && $existing->equals($finiteType)) {
					$indexed[$existingKey] = $finiteType;
					continue 2;
				}
			}

			$indexed[] = $finiteType;
		}

		return $indexed;
	}

	/**
	 * @param array<int|string, Type> $indexed
	 * @param string|null $key the FiniteTypeSet::key() of $finiteType
	 */
	private static function hasFiniteType(array $indexed, ?string $key, Type $finiteType): bool
	{
		if ($key !== null) {
			return array_key_exists($key, $indexed);
		}

		foreach ($indexed as $otherKey => $other) {
			if (is_int($otherKey) && $other->equals($finiteType)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param callable(Type $type): TrinaryLogic $getResult
	 * @param (callable(Type $type): bool)|null  $filter
	 */
	private function intersectResults(
		callable $getResult,
		?callable $filter = null,
	): TrinaryLogic
	{
		$types = $this->types;
		if ($filter !== null) {
			$types = array_filter($types, $filter);
		}
		if (count($types) === 0) {
			return TrinaryLogic::createNo();
		}

		return TrinaryLogic::lazyMaxMin($types, $getResult);
	}

	/**
	 * @param callable(Type $type): Type $getType
	 */
	private function intersectTypes(callable $getType): Type
	{
		return self::intersectOperands(array_map($getType, $this->types));
	}

	/**
	 * The intersection of the members after they were mapped. All of them at once
	 * costs one pairwise reduction; folding them two at a time re-reduces the
	 * growing intersection at every step, which is cubic in the member count.
	 * Only two or more unions need the fold - distributing each over the others
	 * at once multiplies their sizes.
	 *
	 * @param list<Type> $operands
	 */
	private static function intersectOperands(array $operands): Type
	{
		$unionCount = 0;
		foreach ($operands as $operand) {
			if (!$operand instanceof UnionType) {
				continue;
			}
			$unionCount++;
		}
		if ($unionCount < 2) {
			return TypeCombinator::intersect(...$operands);
		}

		$result = $operands[0];
		for ($i = 1, $count = count($operands); $i < $count; $i++) {
			$result = TypeCombinator::intersect($result, $operands[$i]);
		}
		return $result;
	}

	/**
	 * @param callable(Type $type): Type $getType
	 */
	private function intersectTypesPreserveTemplateType(callable $getType): Type
	{
		return $this->intersectTypes(static function (Type $type) use ($getType): Type {
			if ($type instanceof TemplateType) {
				return $type;
			}
			return $getType($type);
		});
	}

	public function toPhpDocNode(): TypeNode
	{
		$baseTypes = [];
		$typesToDescribe = [];
		$skipTypeNames = [];

		$nonEmptyStr = false;
		$nonFalsyStr = false;
		$isList = $this->isList()->yes();
		$isArray = $this->isArray()->yes();
		$isNonEmptyArray = $this->isIterableAtLeastOnce()->yes();
		$describedTypes = [];
		$arrayPrintsArrayAccessories = false;
		foreach ($this->types as $type) {
			if (!$type instanceof ArrayType && !$type instanceof ConstantArrayType) {
				continue;
			}

			$arrayPrintsArrayAccessories = true;
		}

		foreach ($this->getSortedTypes() as $i => $type) {
			if ($type instanceof AccessoryNonEmptyStringType
				|| $type instanceof AccessoryLiteralStringType
				|| $type instanceof AccessoryNumericStringType
				|| $type instanceof AccessoryNonFalsyStringType
				|| $type instanceof AccessoryLowercaseStringType
				|| $type instanceof AccessoryUppercaseStringType
				|| $type instanceof AccessoryDecimalIntegerStringType
			) {
				if ($type instanceof AccessoryNonFalsyStringType) {
					$nonFalsyStr = true;
				}
				if ($type instanceof AccessoryNonEmptyStringType) {
					$nonEmptyStr = true;
				}
				if ($nonEmptyStr && $nonFalsyStr) {
					// prevent redundant 'non-empty-string&non-falsy-string'
					foreach ($typesToDescribe as $key => $typeToDescribe) {
						if (!($typeToDescribe instanceof AccessoryNonEmptyStringType)) {
							continue;
						}

						unset($typesToDescribe[$key]);
					}
				}

				$typesToDescribe[$i] = $type;
				$skipTypeNames[] = 'string';
				continue;
			}

			if ($isList || $isArray) {
				if ($type instanceof ArrayType) {
					$keyType = $type->getKeyType();
					$valueType = $type->getItemType();
					if ($isList) {
						$isMixedValueType = MixedType::isBareMixed($valueType, VerbosityLevel::value()) && !$valueType->isExplicitMixed();
						$identifierTypeNode = new IdentifierTypeNode($isNonEmptyArray ? 'non-empty-list' : 'list');
						if (!$isMixedValueType) {
							$describedTypes[$i] = new GenericTypeNode($identifierTypeNode, [
								$valueType->toPhpDocNode(),
							]);
						} else {
							$describedTypes[$i] = $identifierTypeNode;
						}
					} else {
						$isMixedKeyType = MixedType::isBareMixed($keyType, VerbosityLevel::value()) && !$keyType->isExplicitMixed();
						$isMixedValueType = MixedType::isBareMixed($valueType, VerbosityLevel::value()) && !$valueType->isExplicitMixed();
						$identifierTypeNode = new IdentifierTypeNode($isNonEmptyArray ? 'non-empty-array' : 'array');
						if (!$isMixedKeyType) {
							$describedTypes[$i] = new GenericTypeNode($identifierTypeNode, [
								$keyType->toPhpDocNode(),
								$valueType->toPhpDocNode(),
							]);
						} elseif (!$isMixedValueType) {
							$describedTypes[$i] = new GenericTypeNode($identifierTypeNode, [
								$valueType->toPhpDocNode(),
							]);
						} else {
							$describedTypes[$i] = $identifierTypeNode;
						}
					}
					continue;
				} elseif ($type instanceof ConstantArrayType) {
					$constantArrayTypeNode = $type->toPhpDocNode();
					if ($constantArrayTypeNode instanceof ArrayShapeNode) {
						$newKind = $constantArrayTypeNode->kind;
						if ($isList) {
							if ($isNonEmptyArray && !$type->isIterableAtLeastOnce()->yes()) {
								$newKind = ArrayShapeNode::KIND_NON_EMPTY_LIST;
							} else {
								$newKind = ArrayShapeNode::KIND_LIST;
							}
						} elseif ($isNonEmptyArray && !$type->isIterableAtLeastOnce()->yes()) {
							$newKind = ArrayShapeNode::KIND_NON_EMPTY_ARRAY;
						}

						if ($newKind !== $constantArrayTypeNode->kind) {
							if ($constantArrayTypeNode->sealed) {
								$constantArrayTypeNode = ArrayShapeNode::createSealed($constantArrayTypeNode->items, $newKind);
							} else {
								$constantArrayTypeNode = ArrayShapeNode::createUnsealed($constantArrayTypeNode->items, $constantArrayTypeNode->unsealedType, $newKind);
							}
						}

						$describedTypes[$i] = $constantArrayTypeNode;
						continue;
					}
				}
				// an array or a shape prints them, a recursive type like `__recursive<…>&non-empty-array` does not
				if (($type instanceof NonEmptyArrayType || $type instanceof AccessoryArrayListType) && $arrayPrintsArrayAccessories) {
					continue;
				}
			}

			if (!$type instanceof AccessoryType) {
				$baseTypes[$i] = $type;
				continue;
			}

			$accessoryPhpDocNode = $type->toPhpDocNode();
			if ($accessoryPhpDocNode instanceof IdentifierTypeNode && $accessoryPhpDocNode->name === '') {
				continue;
			}

			$typesToDescribe[$i] = $type;
		}

		foreach ($baseTypes as $i => $type) {
			$typeNode = $type->toPhpDocNode();
			if ($typeNode instanceof GenericTypeNode && $typeNode->type instanceof IdentifierTypeNode && $typeNode->type->name === 'array') {
				$nonEmpty = false;
				$typeName = 'array';
				foreach ($typesToDescribe as $j => $typeToDescribe) {
					if ($typeToDescribe instanceof AccessoryArrayListType) {
						$typeName = 'list';
						if (count($typeNode->genericTypes) > 1) {
							array_shift($typeNode->genericTypes);
						}
					} elseif ($typeToDescribe instanceof NonEmptyArrayType) {
						$nonEmpty = true;
					} else {
						continue;
					}

					unset($typesToDescribe[$j]);
				}

				if ($nonEmpty) {
					$typeName = 'non-empty-' . $typeName;
				}

				$describedTypes[$i] = new GenericTypeNode(
					new IdentifierTypeNode($typeName),
					$typeNode->genericTypes,
				);
				continue;
			}

			if ($typeNode instanceof IdentifierTypeNode && in_array($typeNode->name, $skipTypeNames, true)) {
				continue;
			}

			$describedTypes[$i] = $typeNode;
		}

		foreach ($typesToDescribe as $i => $typeToDescribe) {
			$describedTypes[$i] = $typeToDescribe->toPhpDocNode();
		}

		ksort($describedTypes);

		$describedTypes = array_values($describedTypes);

		if (count($describedTypes) === 1) {
			return $describedTypes[0];
		}

		if (count($describedTypes) === 0) {
			throw new ShouldNotHappenException(sprintf('Intersection consists of %s but there should be at least one base type.', implode('&', array_map(static fn (Type $type) => $type->describe(VerbosityLevel::precise()), $this->types))));
		}

		return new IntersectionTypeNode($describedTypes);
	}

	public function toNativePhpTypeNode(NativeTypePosition $position)
	{
		return NativePhpTypeNodeHelper::intersection($this, $position);
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		foreach ($this->types as $type) {
			if (!$type->hasTemplateOrLateResolvableType()) {
				continue;
			}

			return true;
		}

		return false;
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		foreach ($this->types as $type) {
			if ($type->hasUnresolvedTemplateArgumentType()) {
				return true;
			}
		}

		return false;
	}

	public function toValueSet(): ValueSet
	{
		$valueSet = ValueSet::createUnknown();
		foreach ($this->types as $type) {
			$valueSet = $valueSet->intersect($type->toValueSet());
		}

		return $valueSet;
	}

	public function tryUnion(Type $otherType): ?Type
	{
		return IntersectionAlgebra::tryUnion($this, $otherType);
	}

	public function tryIntersect(Type $otherType): ?Type
	{
		return null;
	}

}
