<?php declare(strict_types = 1);

namespace PHPStan\Type;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Error;
use Exception;
use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\DependencyInjection\ReportUnsafeArrayStringKeyCastingToggle;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\MissingMethodFromReflectionException;
use PHPStan\Reflection\MissingPropertyFromReflectionException;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\Type\UnionTypeClassConstantReflection;
use PHPStan\Reflection\Type\UnionTypeUnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\UnionTypeUnresolvedPropertyPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedPropertyPrototypeReflection;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\Generic\AbsorbedTemplateArgumentType;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\Generic\TemplateIntegerRangeType;
use PHPStan\Type\Generic\TemplateIterableType;
use PHPStan\Type\Generic\TemplateMixedType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\TemplateUnionType;
use PHPStan\Type\Generic\UnresolvedTemplateArgumentType;
use PHPStan\Type\Traits\NonGeneralizableTypeTrait;
use PHPStan\Type\Traits\OperatorTypeTrait;
use Throwable;
use function array_diff_assoc;
use function array_fill_keys;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function spl_object_id;
use function sprintf;
use function str_contains;

/** @api */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/UnionType.cpp')]
class UnionType implements CompoundType
{

	use NonGeneralizableTypeTrait;
	use OperatorTypeTrait;

	public const EQUAL_UNION_CLASSES = [
		DateTimeInterface::class => [DateTimeImmutable::class, DateTime::class],
		Throwable::class => [Error::class, Exception::class], // phpcs:ignore SlevomatCodingStandard.Exceptions.ReferenceThrowableOnly.ReferencedGeneralException
	];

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

	/** @var array<int, string> */
	private array $cachedDescriptions = [];

	/**
	 * Identity-keyed view of $types, built on first use. False once it is known that the
	 * members cannot be keyed at all, so a union of objects pays for the attempt only once.
	 */
	private FiniteTypeSet|false|null $finiteTypeSet = null;

	/** @var list<Type>|null */
	private ?array $finiteTypes = null;

	private ?TrinaryLogic $isNull = null;

	private ?TrinaryLogic $isCallable = null;

	private ?bool $hasTemplateOrLateResolvableType = null;

	/** @var array<int, Type> */
	private array $possiblyLooselyEqualTypes = [];

	/** @var array<int, Type> */
	private array $alwaysLooselyEqualTypes = [];

	/**
	 * @api
	 * @param list<Type> $types
	 */
	public function __construct(private array $types, private bool $normalized = false)
	{
		$throwException = static function () use ($types): void {
			throw new ShouldNotHappenException(sprintf(
				'Cannot create %s with: %s',
				self::class,
				implode(', ', array_map(static fn (Type $type): string => $type->describe(VerbosityLevel::value()), $types)),
			));
		};
		if (count($types) < 2) {
			$throwException();
		}
		foreach ($types as $type) {
			if (!($type instanceof UnionType)) {
				continue;
			}
			if ($type instanceof TemplateType) {
				continue;
			}

			$throwException();
		}
	}

	/** @var array<int, Type> */
	private array $generalizedTypes = [];

	/** @var array<string, Type> */
	private array $cachedGetOffsetValueType = [];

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
	 * @param callable(Type $type): bool $filterCb
	 */
	public function filterTypes(callable $filterCb): Type
	{
		$newTypes = [];
		$changed = false;
		foreach ($this->getTypes() as $innerType) {
			if (!$filterCb($innerType)) {
				$changed = true;
				continue;
			}

			$newTypes[] = $innerType;
		}

		if (!$changed) {
			return $this;
		}

		return TypeCombinator::union(...$newTypes);
	}

	public function isNormalized(): bool
	{
		return $this->normalized;
	}

	public function getFiniteTypeSet(): ?FiniteTypeSet
	{
		$finiteTypeSet = $this->finiteTypeSet ??= FiniteTypeSet::create($this->types) ?? false;
		if ($finiteTypeSet === false) {
			return null;
		}

		return $finiteTypeSet;
	}

	/**
	 * @return list<Type>
	 */
	protected function getSortedTypes(): array
	{
		return $this->sortedTypesCache ??= UnionTypeHelper::sortTypes($this->types);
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
		return array_values(array_unique($this->pickFromTypes(
			static fn (Type $type) => $type->getObjectClassNames(),
			static fn (Type $type) => $type->isObject()->yes(),
		)));
	}

	public function getObjectClassReflections(): array
	{
		return $this->pickFromTypes(
			static fn (Type $type) => $type->getObjectClassReflections(),
			static fn (Type $type) => $type->isObject()->yes(),
		);
	}

	public function getArrays(): array
	{
		return $this->pickFromTypes(
			static fn (Type $type) => $type->getArrays(),
			static fn (Type $type) => $type->isArray()->yes(),
		);
	}

	public function getConstantArrays(): array
	{
		return $this->pickFromTypes(
			static fn (Type $type) => $type->getConstantArrays(),
			static fn (Type $type) => $type->isArray()->yes(),
		);
	}

	public function getConstantStrings(): array
	{
		return $this->pickFromTypes(
			static fn (Type $type) => $type->getConstantStrings(),
			static fn (Type $type) => $type->isString()->yes(),
		);
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		$finiteTypeSet = $this->getFiniteTypeSet();
		if ($finiteTypeSet !== null) {
			$key = FiniteTypeSet::key($type);
			if ($key !== null && $finiteTypeSet->has($key)) {
				return AcceptsResult::createYes();
			}

			if ($finiteTypeSet->isComplete()) {
				if ($key !== null) {
					// A value the union does not hold can still be accepted through scalar
					// coercion, so unlike isSuperTypeOf() the answer is not simply no - but it
					// is the same for every member of a kind, so one member of each is enough.
					// None of the branches below apply to a value: it is not iterable, not
					// compound, and an enum case already is the union of its own cases.
					$result = AcceptsResult::createNo();
					foreach ($finiteTypeSet->getRepresentativesOfOtherKinds($type) as $representative) {
						$result = $result->or($representative->accepts($type, $strictTypes));
					}

					return $result;
				}

				if ($type instanceof self && !$type instanceof TemplateType) {
					$otherFiniteTypeSet = $type->getFiniteTypeSet();
					if ($otherFiniteTypeSet !== null && $otherFiniteTypeSet->isComplete()) {
						// A member standing for a single value never accepts more than one of
						// the other union's values, and the other union has at least two of
						// them - so the member-by-member or() below cannot come out yes, and
						// its result is discarded in favour of the compound answer anyway.
						return $type->isAcceptedBy($this, $strictTypes);
					}
				}
			}
		}

		if ($type instanceof IterableType) {
			return $this->accepts($type->toArrayOrTraversable(), $strictTypes);
		}

		foreach (self::EQUAL_UNION_CLASSES as $baseClass => $classes) {
			if (!$type->equals(new ObjectType($baseClass))) {
				continue;
			}

			$union = TypeCombinator::union(
				...array_map(static fn (string $objectClass): Type => new ObjectType($objectClass), $classes),
			);
			if ($this->accepts($union, $strictTypes)->yes()) {
				return AcceptsResult::createYes();
			}
			break;
		}

		if ($type instanceof self && !$type instanceof TemplateType) {
			// A member accepts the other union only when it accepts each of its members, which
			// this union then accepts too - the member-by-member or() below cannot come out
			// yes unless the compound answer does, and that answer replaces any other. Asking
			// both would walk the members' nested types twice at every level.
			return $type->isAcceptedBy($this, $strictTypes);
		}

		$innerAccepts = [];
		$result = AcceptsResult::createNo();
		foreach ($this->getSortedTypes() as $i => $innerType) {
			$innerResult = $innerType->accepts($type, $strictTypes);
			$innerAccepts[$i] = $innerResult;
			$result = $result->or($innerResult->decorateReasons(static fn (string $reason) => sprintf('Type #%d from the union: %s', $i + 1, $reason)));
		}
		if ($result->yes()) {
			// the reasons are those of the members that do not accept the type,
			// which do not matter once one does
			return AcceptsResult::createYes();
		}

		if ($type instanceof CallableType && $result->maybe() && $this->isSuperTypeOfCallableForms($type)) { // @phpstan-ignore phpstanApi.instanceofType
			return AcceptsResult::createYes();
		}

		// A shape that union() merged from shapes differing at one key is accepted when
		// each of the shapes it holds is, even when no single member accepts all of them.
		$constantArrays = $type->getConstantArrays();
		if (count($constantArrays) === 1 && !$type instanceof TemplateType && $type->isConstantArray()->yes()) {
			if (ArrayAlgebra::acceptsSplitConstantArray($this, $constantArrays[0])) {
				return AcceptsResult::createYes();
			}
		}

		$commonReasons = null;
		foreach ($innerAccepts as $innerResult) {
			if ($commonReasons === null) {
				$commonReasons = $innerResult->reasons;
				continue;
			}
			$commonReasons = array_values(array_intersect($commonReasons, $innerResult->reasons));
		}
		if ($commonReasons !== null && count($commonReasons) > 0) {
			$decorated = [];
			foreach (array_keys($innerAccepts) as $i) {
				foreach ($commonReasons as $reason) {
					$decorated[] = sprintf('Type #%d from the union: %s', $i + 1, $reason);
				}
			}
			$result = new AcceptsResult($result->result, $decorated);
		}

		if ($type instanceof CompoundType && !$type instanceof CallableType && !$type instanceof TemplateType && !$type instanceof IntersectionType) {
			return $type->isAcceptedBy($this, $strictTypes);
		}

		if ($type instanceof TemplateUnionType) {
			return $result->or($type->isAcceptedBy($this, $strictTypes));
		}

		if ($type->isEnum()->yes() && !$this->isEnum()->no()) {
			$enumCasesUnion = TypeCombinator::union(...$type->getEnumCases());
			if (!$type->equals($enumCasesUnion)) {
				return $this->accepts($enumCasesUnion, $strictTypes);
			}
		}

		return $result;
	}

	public function isSuperTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		if (
			($otherType instanceof self && !$otherType instanceof TemplateUnionType)
			|| ($otherType instanceof IterableType && !$otherType instanceof TemplateIterableType)
			|| $otherType instanceof NeverType
			|| ($otherType instanceof IntegerRangeType && !$otherType instanceof TemplateIntegerRangeType)
			// stands for its delegate, which can itself be a union
			|| $otherType instanceof UnresolvedTemplateArgumentType
			// unfolds to its members, each of which another member here can hold
			|| $otherType instanceof RecursiveType
		) {
			return $otherType->isSubTypeOf($this);
		}

		$types = $this->types;
		$finiteTypeSet = $this->getFiniteTypeSet();
		if ($finiteTypeSet !== null) {
			$key = FiniteTypeSet::key($otherType);
			if ($key !== null) {
				if ($finiteTypeSet->has($key)) {
					return IsSuperTypeOfResult::createYes();
				}

				// Every keyed member stands for a different value than $otherType, so all of
				// them answer no - only the members that could not be keyed are left to ask.
				if ($finiteTypeSet->isComplete()) {
					return IsSuperTypeOfResult::createNo();
				}

				$types = $finiteTypeSet->getOthers();
			}
		}

		$results = [];
		foreach ($types as $innerType) {
			$result = $innerType->isSuperTypeOf($otherType);
			if ($result->yes()) {
				return $result;
			}
			$results[] = $result;
		}
		$result = IsSuperTypeOfResult::createNo()->or(...$results);

		if (
			$otherType instanceof TemplateUnionType
			|| ($otherType instanceof LateResolvableType && $otherType instanceof CompoundType && !$otherType instanceof TemplateType)
		) {
			return $result->or($otherType->isSubTypeOf($this));
		}

		if ($otherType instanceof CallableType && $result->maybe() && $this->isSuperTypeOfCallableForms($otherType)) { // @phpstan-ignore phpstanApi.instanceofType
			return IsSuperTypeOfResult::createYes();
		}

		return $result;
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		$containment = $this->finiteTypeSetContainedIn($otherType, false);
		if ($containment !== null) {
			if ($containment->maybe()) {
				return IsSuperTypeOfResult::createMaybe();
			}

			return IsSuperTypeOfResult::createFromBoolean($containment->yes());
		}

		$results = array_map(static fn (Type $innerType) => $otherType->isSuperTypeOf($innerType), $this->types);
		if ($this->hasClosureMember()) {
			$results = ClosureOrigin::combineOverloadIsSuperTypeOfResults($this->types, $results);
		}

		return IsSuperTypeOfResult::extremeIdentity(...$results);
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		// Unlike isSubTypeOf() only the positive answer holds: a member $acceptingType does
		// not hold can still be accepted through scalar coercion.
		$containment = $this->finiteTypeSetContainedIn($acceptingType, true);
		if ($containment !== null && $containment->yes()) {
			return AcceptsResult::createYes();
		}

		$results = array_map(static fn (Type $innerType) => $acceptingType->accepts($innerType, $strictTypes), $this->types);
		if ($this->hasClosureMember()) {
			$results = ClosureOrigin::combineOverloadAcceptsResults($this->types, $results);
		}

		return AcceptsResult::extremeIdentity(...$results);
	}

	/** Closure members of one overloaded callee answer together, see ClosureOrigin::combineOverloadAcceptsResults(). */
	private function hasClosureMember(): bool
	{
		foreach ($this->types as $type) {
			if ($type instanceof ClosureType) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether $otherType holds every member of this one, or null when the question cannot
	 * be settled from the identity maps alone.
	 *
	 * $otherType is compared as a set of values: a union through its own map, a single
	 * finite value as the one-member set holding it.
	 *
	 * $yesOnly skips the completeness requirement on the other union: a member missing from
	 * its map only rules out the yes answer, which is all the caller is after.
	 */
	private function finiteTypeSetContainedIn(Type $otherType, bool $yesOnly): ?TrinaryLogic
	{
		if (!$otherType instanceof self || $otherType instanceof TemplateType) {
			// A single value covers a member iff they are the same value, and no member
			// stands for a value it is not keyed by - so one lookup answers for every member
			// at once. This is the shape TypeCombinator::remove() takes to ask whether
			// removing a value empties a union of values, and the only way a non-union other
			// type reaches this helper at all. Its key comes first: without one, such as for
			// string accepting a union of strings, this union's set is not built.
			$key = FiniteTypeSet::key($otherType);
			if ($key === null) {
				return null;
			}

			$finiteTypeSet = $this->getFiniteTypeSet();
			if ($finiteTypeSet === null || !$finiteTypeSet->isComplete()) {
				return null;
			}

			$containment = $finiteTypeSet->containedInKey($key);

			// No constant value accepts another one - not even a numeric string an int, in
			// either direction - so today accepts() agrees with isSuperTypeOf() here and this
			// guard never changes an answer. It is kept because that is a fact about the
			// current value types rather than something the identity map guarantees: a value
			// the map does not hold being accepted anyway is exactly what accepts() is
			// allowed to do, and all isAcceptedBy() wants from the map is the yes.
			if (!$containment->yes() && $yesOnly) {
				return null;
			}

			return $containment;
		}

		$finiteTypeSet = $this->getFiniteTypeSet();
		if ($finiteTypeSet === null || !$finiteTypeSet->isComplete()) {
			return null;
		}

		$otherFiniteTypeSet = $otherType->getFiniteTypeSet();
		if ($otherFiniteTypeSet === null) {
			return null;
		}

		$containment = $finiteTypeSet->containedIn($otherFiniteTypeSet);
		if (!$containment->yes() && ($yesOnly || !$otherFiniteTypeSet->isComplete())) {
			return null;
		}

		return $containment;
	}

	public function equals(Type $type): bool
	{
		if (!$type instanceof static) {
			return false;
		}

		if (count($this->types) !== count($type->types)) {
			return false;
		}

		$finiteTypeSet = $this->getFiniteTypeSet();
		if ($finiteTypeSet !== null && $finiteTypeSet->isComplete()) {
			$otherFiniteTypeSet = $type->getFiniteTypeSet();
			if ($otherFiniteTypeSet !== null && $otherFiniteTypeSet->isComplete()) {
				return $finiteTypeSet->containedIn($otherFiniteTypeSet)->yes();
			}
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
		$benevolent = $this instanceof BenevolentUnionType;
		$joinTypes = static function (array $types) use ($level, $benevolent): string {
			$typeNames = [];
			foreach ($types as $i => $type) {
				if ($type instanceof ClosureType || $type instanceof CallableType || $type instanceof TemplateUnionType) {
					$typeNames[] = sprintf('(%s)', $type->describe($level));
				} elseif ($type instanceof TemplateType) {
					$isLast = $i >= count($types) - 1;
					$bound = $type->getBound();
					if (
						!$isLast
						&& ($level->isTypeOnly() || $level->isValue())
						&& !($bound instanceof MixedType && $bound->getSubtractedType() === null && !$bound instanceof TemplateMixedType)
					) {
						$typeNames[] = sprintf('(%s)', $type->describe($level));
					} else {
						$typeNames[] = $type->describe($level);
					}
				} elseif ($type instanceof IntersectionType) {
					$intersectionDescription = $type->describe($level);
					if (str_contains($intersectionDescription, '&')) {
						$typeNames[] = sprintf('(%s)', $intersectionDescription);
					} else {
						$typeNames[] = $intersectionDescription;
					}
				} else {
					$typeNames[] = $type->describe($level);
				}
			}

			if ($level->isPrecise() || $level->isCache()) {
				$duplicates = array_diff_assoc($typeNames, array_unique($typeNames));
				if (count($duplicates) > 0) {
					$indexByDuplicate = array_fill_keys($duplicates, 0);
					foreach ($typeNames as $key => $typeName) {
						if (!isset($indexByDuplicate[$typeName])) {
							continue;
						}

						$typeNames[$key] = $typeName . '#' . ++$indexByDuplicate[$typeName];
					}
				}
			} else {
				$typeNames = array_unique($typeNames);
			}

			if (count($typeNames) > 1024) {
				$description = implode('|', array_slice($typeNames, 0, 1024)) . "|\u{2026}";
			} else {
				$description = implode('|', $typeNames);
			}

			// the members of a benevolent union can describe the same, like decimal-int-string and non-empty-string as string
			if ($benevolent && count($typeNames) > 1) {
				return '(' . $description . ')';
			}

			return $description;
		};

		return $this->cachedDescriptions[$level->getLevelValue()] = $level->handle(
			function () use ($joinTypes): string {
				$types = TypeCombinator::union(...array_map(static function (Type $type): Type {
					if (
						$type->isConstantValue()->yes()
						&& $type->isTrue()->or($type->isFalse())->no()
					) {
						return $type->generalize(GeneralizePrecision::lessSpecific());
					}

					return $type;
				}, $this->getSortedTypes()));

				if ($types instanceof UnionType) {
					return $joinTypes($types->getSortedTypes());
				}

				return $joinTypes([$types]);
			},
			fn (): string => $joinTypes($this->getSortedTypes()),
		);
	}

	/**
	 * @param callable(Type $type): TrinaryLogic $canCallback
	 * @param callable(Type $type): TrinaryLogic $hasCallback
	 */
	private function hasInternal(
		callable $canCallback,
		callable $hasCallback,
	): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->types, static function (Type $type) use ($canCallback, $hasCallback): TrinaryLogic {
			if ($canCallback($type)->no()) {
				return TrinaryLogic::createNo();
			}

			return $hasCallback($type);
		});
	}

	public function getTemplateType(string $ancestorClassName, string $templateTypeName): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getTemplateType($ancestorClassName, $templateTypeName));
	}

	public function isObject(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->isObject());
	}

	public function getClassStringType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getClassStringType());
	}

	public function isEnum(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->isEnum());
	}

	public function canAccessProperties(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->canAccessProperties());
	}

	public function hasProperty(string $propertyName): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->hasProperty($propertyName));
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

		$propertiesCount = count($propertyPrototypes);
		if ($propertiesCount === 0) {
			throw new MissingPropertyFromReflectionException($this->describe(VerbosityLevel::typeOnly()), $propertyName);
		}

		if ($propertiesCount === 1) {
			return $propertyPrototypes[0];
		}

		return new UnionTypeUnresolvedPropertyPrototypeReflection($propertyPrototypes);
	}

	public function hasInstanceProperty(string $propertyName): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->hasInstanceProperty($propertyName));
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

		$propertiesCount = count($propertyPrototypes);
		if ($propertiesCount === 0) {
			throw new MissingPropertyFromReflectionException($this->describe(VerbosityLevel::typeOnly()), $propertyName);
		}

		if ($propertiesCount === 1) {
			return $propertyPrototypes[0];
		}

		return new UnionTypeUnresolvedPropertyPrototypeReflection($propertyPrototypes);
	}

	public function hasStaticProperty(string $propertyName): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->hasStaticProperty($propertyName));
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

		$propertiesCount = count($propertyPrototypes);
		if ($propertiesCount === 0) {
			throw new MissingPropertyFromReflectionException($this->describe(VerbosityLevel::typeOnly()), $propertyName);
		}

		if ($propertiesCount === 1) {
			return $propertyPrototypes[0];
		}

		return new UnionTypeUnresolvedPropertyPrototypeReflection($propertyPrototypes);
	}

	public function canCallMethods(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->canCallMethods());
	}

	public function hasMethod(string $methodName): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->hasMethod($methodName));
	}

	public function getMethod(string $methodName, ClassMemberAccessAnswerer $scope): ExtendedMethodReflection
	{
		return $this->getUnresolvedMethodPrototype($methodName, $scope)->getTransformedMethod();
	}

	public function getUnresolvedMethodPrototype(string $methodName, ClassMemberAccessAnswerer $scope): UnresolvedMethodPrototypeReflection
	{
		$methodPrototypes = [];
		foreach ($this->types as $type) {
			if (!$type->hasMethod($methodName)->yes()) {
				continue;
			}

			$prototype = $type->getUnresolvedMethodPrototype($methodName, $scope);
			if ($this instanceof TemplateType) {
				$prototype = $prototype->withCalledOnType($this);
			}
			$methodPrototypes[] = $prototype;
		}

		$methodsCount = count($methodPrototypes);
		if ($methodsCount === 0) {
			throw new MissingMethodFromReflectionException($this->describe(VerbosityLevel::typeOnly()), $methodName);
		}

		if ($methodsCount === 1) {
			return $methodPrototypes[0];
		}

		return new UnionTypeUnresolvedMethodPrototypeReflection($methodName, $methodPrototypes);
	}

	public function canAccessConstants(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->canAccessConstants());
	}

	public function hasConstant(string $constantName): TrinaryLogic
	{
		return $this->hasInternal(
			static fn (Type $type): TrinaryLogic => $type->canAccessConstants(),
			static fn (Type $type): TrinaryLogic => $type->hasConstant($constantName),
		);
	}

	public function getConstant(string $constantName): ClassConstantReflection
	{
		$bleedingEdge = BleedingEdgeToggle::isBleedingEdge();
		$constants = [];
		foreach ($this->types as $type) {
			if (!$type->hasConstant($constantName)->yes()) {
				continue;
			}

			$constant = $type->getConstant($constantName);
			if (!$bleedingEdge) {
				// without bleeding edge, the constant of the first member having it
				return $constant;
			}

			$constants[] = $constant;
		}

		if (count($constants) === 0) {
			throw new ShouldNotHappenException();
		}

		if (count($constants) === 1) {
			return $constants[0];
		}

		return new UnionTypeClassConstantReflection($constants);
	}

	public function isIterable(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->isIterable());
	}

	public function isIterableAtLeastOnce(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->isIterableAtLeastOnce());
	}

	public function getArraySize(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getArraySize());
	}

	public function getIterableKeyType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getIterableKeyType());
	}

	public function getFirstIterableKeyType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getFirstIterableKeyType());
	}

	public function getLastIterableKeyType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getLastIterableKeyType());
	}

	public function getIterableValueType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getIterableValueType());
	}

	public function getFirstIterableValueType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getFirstIterableValueType());
	}

	public function getLastIterableValueType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getLastIterableValueType());
	}

	public function isArray(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isArray());
	}

	public function isConstantArray(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isConstantArray());
	}

	public function isOversizedArray(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isOversizedArray());
	}

	public function isList(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isList());
	}

	public function isString(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isString());
	}

	public function isNumericString(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isNumericString());
	}

	public function isDecimalIntegerString(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isDecimalIntegerString());
	}

	public function isNonEmptyString(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isNonEmptyString());
	}

	public function isNonFalsyString(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isNonFalsyString());
	}

	public function isLiteralString(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isLiteralString());
	}

	public function getStringRefinement(): ?int
	{
		return null;
	}

	public function isLowercaseString(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isLowercaseString());
	}

	public function isUppercaseString(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isUppercaseString());
	}

	public function isClassString(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isClassString());
	}

	public function getClassStringObjectType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getClassStringObjectType());
	}

	public function getObjectTypeOrClassStringObjectType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getObjectTypeOrClassStringObjectType());
	}

	public function isVoid(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->isVoid());
	}

	public function isScalar(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->isScalar());
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		return $this->notBenevolentUnionResults(
			static fn (Type $innerType): TrinaryLogic => $innerType->looseCompare($type, $phpVersion)->toTrinaryLogic(),
		)->toBooleanType();
	}

	public function isOffsetAccessible(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->isOffsetAccessible());
	}

	public function isOffsetAccessLegal(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->isOffsetAccessLegal());
	}

	public function hasOffsetValueType(Type $offsetType): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->hasOffsetValueType($offsetType));
	}

	public function getOffsetValueType(Type $offsetType): Type
	{
		// Immutable, so it answers the same way every time - remembered
		// because comparing nested shapes looks the same offset up on the
		// same union once per path leading to it, and a new union each time
		// would also defeat the memos of the types inside the result.
		return $this->cachedGetOffsetValueType[$offsetType->describe(VerbosityLevel::cache())] ??= $this->doGetOffsetValueType($offsetType);
	}

	private function doGetOffsetValueType(Type $offsetType): Type
	{
		$types = [];
		foreach ($this->types as $innerType) {
			$valueType = $innerType->getOffsetValueType($offsetType);
			if ($valueType instanceof ErrorType) {
				continue;
			}

			$types[] = $valueType;
		}

		if (count($types) === 0) {
			return new ErrorType();
		}

		return TypeCombinator::union(...$types);
	}

	public function setOffsetValueType(?Type $offsetType, Type $valueType, bool $unionValues = true): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->setOffsetValueType($offsetType, $valueType));
	}

	public function setExistingOffsetValueType(Type $offsetType, Type $valueType): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->setExistingOffsetValueType($offsetType, $valueType));
	}

	public function unsetOffset(Type $offsetType): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->unsetOffset($offsetType));
	}

	public function getKeysArrayFiltered(Type $filterValueType, TrinaryLogic $strict): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getKeysArrayFiltered($filterValueType, $strict));
	}

	public function getKeysArray(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getKeysArray());
	}

	public function getValuesArray(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getValuesArray());
	}

	public function chunkArray(Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->chunkArray($lengthType, $preserveKeys));
	}

	public function fillKeysArray(Type $valueType): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->fillKeysArray($valueType));
	}

	public function flipArray(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->flipArray());
	}

	public function intersectKeyArray(Type $otherArraysType): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->intersectKeyArray($otherArraysType));
	}

	public function popArray(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->popArray());
	}

	public function reverseArray(TrinaryLogic $preserveKeys): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->reverseArray($preserveKeys));
	}

	public function searchArray(Type $needleType, ?TrinaryLogic $strict = null): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->searchArray($needleType, $strict));
	}

	public function shiftArray(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->shiftArray());
	}

	public function shuffleArray(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->shuffleArray());
	}

	public function sliceArray(Type $offsetType, Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->sliceArray($offsetType, $lengthType, $preserveKeys));
	}

	public function spliceArray(Type $offsetType, Type $lengthType, Type $replacementType): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->spliceArray($offsetType, $lengthType, $replacementType));
	}

	public function truncateListToSize(Type $sizeType): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->truncateListToSize($sizeType));
	}

	public function makeListMaybe(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->makeListMaybe());
	}

	public function mapValueType(callable $cb): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->mapValueType($cb));
	}

	public function mapKeyType(callable $cb): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->mapKeyType($cb));
	}

	public function makeAllArrayKeysOptional(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->makeAllArrayKeysOptional());
	}

	public function changeKeyCaseArray(?int $case): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->changeKeyCaseArray($case));
	}

	public function filterArrayRemovingFalsey(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->filterArrayRemovingFalsey());
	}

	public function getEnumCases(): array
	{
		return $this->pickFromTypes(
			static fn (Type $type) => $type->getEnumCases(),
			static fn (Type $type) => $type->isObject()->yes(),
		);
	}

	public function getEnumCaseObject(): ?EnumCaseObjectType
	{
		$cases = $this->getEnumCases();

		if (count($cases) === 1) {
			return $cases[0];
		}

		return null;
	}

	public function isCallable(): TrinaryLogic
	{
		return $this->isCallable ??= $this->unionResults(static fn (Type $type): TrinaryLogic => $type->isCallable());
	}

	public function getCallableParametersAcceptors(ClassMemberAccessAnswerer $scope): array
	{
		$acceptors = [];

		foreach ($this->types as $type) {
			if ($type->isCallable()->no()) {
				continue;
			}

			$acceptors = array_merge($acceptors, $type->getCallableParametersAcceptors($scope));
		}

		if (count($acceptors) === 0) {
			throw new ShouldNotHappenException();
		}

		return $acceptors;
	}

	public function isCloneable(): TrinaryLogic
	{
		return $this->unionResults(static fn (Type $type): TrinaryLogic => $type->isCloneable());
	}

	public function isSmallerThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isSmallerThan($otherType, $phpVersion));
	}

	public function isSmallerThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isSmallerThanOrEqual($otherType, $phpVersion));
	}

	public function getKindMask(): int
	{
		$mask = 0;
		foreach ($this->types as $type) {
			$mask |= $type->getKindMask();
		}

		return $mask;
	}

	public function isNull(): TrinaryLogic
	{
		return $this->isNull ??= $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isNull());
	}

	public function isConstantValue(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isConstantValue());
	}

	public function isConstantScalarValue(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isConstantScalarValue());
	}

	public function getConstantScalarTypes(): array
	{
		return $this->notBenevolentPickFromTypes(static fn (Type $type) => $type->getConstantScalarTypes());
	}

	public function getConstantScalarValues(): array
	{
		return $this->notBenevolentPickFromTypes(static fn (Type $type) => $type->getConstantScalarValues());
	}

	public function isTrue(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isTrue());
	}

	public function isFalse(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isFalse());
	}

	public function isBoolean(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isBoolean());
	}

	public function isFloat(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isFloat());
	}

	public function isInteger(): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $type->isInteger());
	}

	public function getSmallerType(PhpVersion $phpVersion): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getSmallerType($phpVersion));
	}

	public function getSmallerOrEqualType(PhpVersion $phpVersion): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getSmallerOrEqualType($phpVersion));
	}

	public function getGreaterType(PhpVersion $phpVersion): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getGreaterType($phpVersion));
	}

	public function getGreaterOrEqualType(PhpVersion $phpVersion): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->getGreaterOrEqualType($phpVersion));
	}

	public function isGreaterThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $otherType->isSmallerThan($type, $phpVersion));
	}

	public function isGreaterThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->notBenevolentUnionResults(static fn (Type $type): TrinaryLogic => $otherType->isSmallerThanOrEqual($type, $phpVersion));
	}

	public function toBoolean(): BooleanType
	{
		/** @var BooleanType $type */
		$type = $this->unionTypes(static fn (Type $type): BooleanType => $type->toBoolean());

		return $type;
	}

	public function toNumber(): Type
	{
		$type = $this->unionTypes(static fn (Type $type): Type => $type->toNumber());

		return $type;
	}

	public function toNumberSet(): ?NumberSet
	{
		$integerIntervals = [];
		$floatIntervals = [];
		$nan = false;
		foreach ($this->types as $type) {
			$numberSet = $type->toNumberSet();
			if ($numberSet === null) {
				return null;
			}

			$integerIntervals = array_merge($integerIntervals, $numberSet->getIntegerIntervals());
			$floatIntervals = array_merge($floatIntervals, $numberSet->getFloatIntervals());
			$nan = $nan || $numberSet->hasNan();
		}

		return new NumberSet($integerIntervals, $floatIntervals, $nan);
	}

	public function toBitwiseNotType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->toBitwiseNotType());
	}

	public function toGetClassResultType(): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->toGetClassResultType());
	}

	public function toClassConstantType(ReflectionProvider $reflectionProvider): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->toClassConstantType($reflectionProvider));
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

		return new ClassNameToObjectTypeResult(TypeCombinator::union(...$types), $uncertainty);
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

		return new ClassNameToObjectTypeResult(TypeCombinator::union(...$types), $uncertainty);
	}

	public function toAbsoluteNumber(): Type
	{
		$type = $this->unionTypes(static fn (Type $type): Type => $type->toAbsoluteNumber());

		return $type;
	}

	public function toString(): Type
	{
		$type = $this->unionTypes(static fn (Type $type): Type => $type->toString());

		return $type;
	}

	public function toInteger(): Type
	{
		$type = $this->unionTypes(static fn (Type $type): Type => $type->toInteger());

		return $type;
	}

	public function toFloat(): Type
	{
		$type = $this->unionTypes(static fn (Type $type): Type => $type->toFloat());

		return $type;
	}

	public function toArray(): Type
	{
		$type = $this->unionTypes(static fn (Type $type): Type => $type->toArray());

		return $type;
	}

	public function toArrayKey(): Type
	{
		$level = ReportUnsafeArrayStringKeyCastingToggle::getLevel();
		if ($level !== ReportUnsafeArrayStringKeyCastingToggle::PREVENT || $this->isInteger()->no()) {
			return $this->unionTypes(static fn (Type $type): Type => $type->toArrayKey());
		}

		return $this->unionTypes(static function (Type $type): Type {
			if ($type instanceof StringType) { // @phpstan-ignore phpstanApi.instanceofType
				return $type;
			}

			return $type->toArrayKey();
		});
	}

	public function toCoercedArgumentType(bool $strictTypes): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->toCoercedArgumentType($strictTypes));
	}

	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
	{
		if ($receivedType instanceof IterableType) {
			$receivedType = $receivedType->toArrayOrTraversable();
		}

		// A received type that one of the members definitely accepts is
		// absorbed by that member: it tells nothing about the other members,
		// so T|null receiving null must not bind T. Only what no member
		// absorbs is inferred against the remaining members below.
		// never is the exception: every member is its supertype, so which
		// member absorbs it is meaningless - it always has to be inferred.
		$types = TemplateTypeMap::createEmpty();
		$receivedTypes = $receivedType instanceof UnionType ? $receivedType->getTypes() : [$receivedType];
		$remainingReceivedTypes = [];
		foreach ($receivedTypes as $receivedInnerType) {
			if ($receivedInnerType instanceof NeverType) {
				$remainingReceivedTypes[] = $receivedInnerType;
				continue;
			}
			foreach ($this->types as $type) {
				if ($type->isSuperTypeOf($receivedInnerType)->yes()) {
					$types = $types->union($type->inferTemplateTypes($receivedInnerType));
					continue 2;
				}
			}
			$remainingReceivedTypes[] = $receivedInnerType;
		}
		if (count($remainingReceivedTypes) === 0) {
			return $types->union($this->getAbsorbedTemplateTypes($types));
		}
		if (count($remainingReceivedTypes) !== count($receivedTypes)) {
			$receivedType = TypeCombinator::union(...$remainingReceivedTypes);
		}

		foreach ($this->types as $type) {
			if (self::getNakedTemplateType($type) !== null) {
				continue;
			}
			$types = $types->union($type->inferTemplateTypes($receivedType));
		}

		// the parts of the argument the other members infer nothing from, like 1 of
		// 1|array{2} for T|array<T>, are values of the naked templates
		$receivedParts = $receivedType instanceof UnionType ? $receivedType->getTypes() : [$receivedType];
		$receivedForNaked = [];
		foreach ($receivedParts as $receivedInnerType) {
			foreach ($this->types as $type) {
				if (self::getNakedTemplateType($type) !== null) {
					continue;
				}
				// a recursive member infers nothing from what it is already inferring from
				// further out, like the nested arrays of __recursive<array<T|__recursion>>
				if (
					!$type->inferTemplateTypes($receivedInnerType)->isEmpty()
					|| ($type instanceof RecursiveType && !$receivedInnerType instanceof NeverType && TemplateTypeHelper::resolveToBounds($type)->isSuperTypeOf($receivedInnerType)->yes())
				) {
					continue 2;
				}
			}
			$receivedForNaked[] = $receivedInnerType;
		}
		if (count($receivedForNaked) === 0) {
			return $types;
		}

		// an argument no other member takes a part of stays whole: a template type with
		// a union bound or a benevolent union is more than the union of its members
		$receivedForNakedType = count($receivedForNaked) === count($receivedParts)
			? $receivedType
			: TypeCombinator::union(...$receivedForNaked);
		foreach ($this->types as $type) {
			if (self::getNakedTemplateType($type) === null) {
				continue;
			}
			$types = $types->union($type->inferTemplateTypes($receivedForNakedType));
		}

		return $types;
	}

	private static function getNakedTemplateType(Type $type): ?TemplateType
	{
		if ($type instanceof TemplateType) {
			return $type;
		}

		if ($type instanceof GenericClassStringType) {
			$genericType = $type->getGenericType();
			if ($genericType instanceof TemplateType) {
				return $genericType;
			}
		}

		return null;
	}

	/**
	 * Naked template members that the absorption above left without a type were not
	 * forgotten - the parameter type declares them next to a member that took the
	 * whole argument, so there was nothing for them to infer from.
	 */
	private function getAbsorbedTemplateTypes(TemplateTypeMap $inferred): TemplateTypeMap
	{
		$absorbed = [];
		foreach ($this->types as $type) {
			$templateType = self::getNakedTemplateType($type);
			if ($templateType === null) {
				continue;
			}
			if ($inferred->hasType($templateType->getName())) {
				continue;
			}

			$absorbed[$templateType->getName()] = new AbsorbedTemplateArgumentType();
		}

		if (count($absorbed) === 0) {
			return TemplateTypeMap::createEmpty();
		}

		return new TemplateTypeMap($absorbed);
	}

	public function inferTemplateTypesOn(Type $templateType): TemplateTypeMap
	{
		$types = TemplateTypeMap::createEmpty();

		foreach ($this->types as $type) {
			$types = $types->union($templateType->inferTemplateTypes($type));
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
			return TypeCombinator::union(...$types);
		}

		return $this;
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		$rightTypes = TypeUtils::flattenTypes($right);
		$newTypes = [];
		$changed = false;
		foreach ($this->types as $innerType) {
			$candidates = [];
			foreach ($rightTypes as $i => $rightType) {
				if (!$innerType->isSuperTypeOf($rightType)->yes()) {
					continue;
				}

				$candidates[] = $rightType;
				unset($rightTypes[$i]);
			}

			if (count($candidates) === 0) {
				$newTypes[] = $innerType;
				continue;
			}

			$newType = $cb($innerType, TypeCombinator::union(...$candidates));
			if ($innerType !== $newType) {
				$changed = true;
			}

			$newTypes[] = $newType;
		}

		if ($changed) {
			return TypeCombinator::union(...$newTypes);
		}

		return $this;
	}

	public function tryRemove(Type $typeToRemove): ?Type
	{
		$finiteTypeSet = $this->getFiniteTypeSet();
		if ($finiteTypeSet !== null && $finiteTypeSet->isComplete()) {
			$key = FiniteTypeSet::key($typeToRemove);
			if ($key !== null) {
				if (!$finiteTypeSet->has($key)) {
					return null;
				}

				$remainingTypes = [];
				foreach ($finiteTypeSet->getMembers() as $memberKey => $member) {
					if ($memberKey === $key) {
						continue;
					}

					$remainingTypes[] = $member;
				}

				if (count($remainingTypes) === 1) {
					return $remainingTypes[0];
				}

				return new UnionType($remainingTypes);
			}

			// Every member of this union is a distinct value, and so is every member
			// of the removed one: the result is their set difference, which no order
			// of removals can sharpen. Taking it in one pass keeps removing a union
			// of values linear instead of re-deriving this union once per value.
			if ($typeToRemove instanceof self) {
				$keysToRemove = [];
				foreach ($typeToRemove->getTypes() as $innerTypeToRemove) {
					$innerKey = FiniteTypeSet::key($innerTypeToRemove);
					if ($innerKey === null) {
						$keysToRemove = null;
						break;
					}

					$keysToRemove[$innerKey] = true;
				}

				if ($keysToRemove !== null) {
					$remainingTypes = [];
					$removedAny = false;
					foreach ($finiteTypeSet->getMembers() as $memberKey => $member) {
						if (array_key_exists($memberKey, $keysToRemove)) {
							$removedAny = true;
							continue;
						}

						$remainingTypes[] = $member;
					}

					if (!$removedAny) {
						return null;
					}

					if (count($remainingTypes) === 0) {
						return new NeverType();
					}

					if (count($remainingTypes) === 1) {
						return $remainingTypes[0];
					}

					return new UnionType($remainingTypes);
				}
			}
		}

		$innerTypes = [];
		$changed = false;
		foreach ($this->types as $innerType) {
			$removed = TypeCombinator::remove($innerType, $typeToRemove);
			if (!$removed->equals($innerType)) {
				$changed = true;
			}
			if ($removed instanceof NeverType) {
				continue;
			}
			if ($removed instanceof self && !$removed instanceof TemplateType) {
				foreach ($removed->getTypes() as $removedInnerType) {
					$innerTypes[] = $removedInnerType;
				}
			} else {
				$innerTypes[] = $removed;
			}
		}

		if (!$changed) {
			return null;
		}

		if (count($innerTypes) === 0) {
			return new NeverType();
		}

		if (count($innerTypes) === 1) {
			return $innerTypes[0];
		}

		return new UnionType($innerTypes);
	}

	public function arithmeticPower(Type $exponent, PhpVersion $phpVersion): Type
	{
		return $this->unionTypes(static fn (Type $type): Type => $type->arithmeticPower($exponent, $phpVersion));
	}

	public function getFiniteTypes(): array
	{
		if ($this->finiteTypes !== null) {
			return $this->finiteTypes;
		}

		$types = $this->notBenevolentPickFromTypes(static fn (Type $type) => $type->getFiniteTypes());
		$uniquedTypes = [];
		foreach ($types as $type) {
			// These are finite types, so FiniteTypeSet keys them by the value they
			// stand for - which is what the uniquing wants and what describe() was
			// standing in for. Floats have no such key (equals() does not agree with
			// value identity for them) and keep describing themselves.
			$uniquedTypes[FiniteTypeSet::key($type) ?? $type->describe(VerbosityLevel::cache())] = $type;
		}

		if (count($uniquedTypes) > InitializerExprTypeResolver::CALCULATE_SCALARS_LIMIT) {
			return $this->finiteTypes = [];
		}

		return $this->finiteTypes = array_values($uniquedTypes);
	}

	/**
	 * @param callable(Type $type): TrinaryLogic $getResult
	 */
	protected function unionResults(callable $getResult): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->types, $getResult);
	}

	/**
	 * @param callable(Type $type): TrinaryLogic $getResult
	 */
	private function notBenevolentUnionResults(callable $getResult): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->types, $getResult);
	}

	/**
	 * @param callable(Type $type): Type $getType
	 */
	protected function unionTypes(callable $getType): Type
	{
		$newTypes = [];
		$changed = false;
		foreach ($this->types as $type) {
			$newType = $getType($type);
			if ($newType !== $type) {
				$changed = true;
			}
			$newTypes[] = $newType;
		}

		if (!$changed) {
			return $this;
		}

		// a join of what the members answer, such as the values of all their arrays
		return TypeCombinator::widen(TypeCombinator::union(...$newTypes));
	}

	/**
	 * @template T
	 * @param callable(Type $type): list<T> $getValues
	 * @param callable(Type $type): bool $criteria
	 * @return list<T>
	 */
	protected function pickFromTypes(
		callable $getValues,
		callable $criteria,
	): array
	{
		$values = [];
		foreach ($this->types as $type) {
			$innerValues = $getValues($type);
			if ($innerValues === []) {
				return [];
			}

			foreach ($innerValues as $innerType) {
				$values[] = $innerType;
			}
		}

		return $values;
	}

	public function toPhpDocNode(): TypeNode
	{
		return new UnionTypeNode(array_map(static fn (Type $type) => $type->toPhpDocNode(), $this->getSortedTypes()));
	}

	public function toNativePhpTypeNode(NativeTypePosition $position)
	{
		return NativePhpTypeNodeHelper::union($this, $position);
	}

	/**
	 * @template T
	 * @param callable(Type $type): list<T> $getValues
	 * @return list<T>
	 */
	private function notBenevolentPickFromTypes(callable $getValues): array
	{
		$values = [];
		foreach ($this->types as $type) {
			$innerValues = $getValues($type);
			if ($innerValues === []) {
				return [];
			}

			foreach ($innerValues as $innerType) {
				$values[] = $innerType;
			}
		}

		return $values;
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		if ($this->hasTemplateOrLateResolvableType !== null) {
			return $this->hasTemplateOrLateResolvableType;
		}

		foreach ($this->types as $type) {
			if (!$type->hasTemplateOrLateResolvableType()) {
				continue;
			}

			return $this->hasTemplateOrLateResolvableType = true;
		}

		return $this->hasTemplateOrLateResolvableType = false;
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

	public function getPossiblyLooselyEqualType(PhpVersion $phpVersion): Type
	{
		return $this->possiblyLooselyEqualTypes[$phpVersion->getVersionId()] ??= $this->toValueSet()->getPossiblyLooselyEqualType($phpVersion);
	}

	public function getAlwaysLooselyEqualType(PhpVersion $phpVersion): Type
	{
		return $this->alwaysLooselyEqualTypes[$phpVersion->getVersionId()] ??= $this->toValueSet()->getAlwaysLooselyEqualType($phpVersion);
	}

	public function toValueSet(): ValueSet
	{
		$valueSet = ValueSet::createEmpty();
		foreach ($this->types as $type) {
			$valueSet = $valueSet->union($type->toValueSet());
		}

		return $valueSet;
	}

	public function tryUnion(Type $otherType): ?Type
	{
		return null;
	}

	public function tryIntersect(Type $otherType): ?Type
	{
		return null;
	}

	private function isSuperTypeOfCallableForms(CallableType $callable): bool
	{
		if ($this->isArray()->no() || $this->isObject()->no() || $this->isString()->no()) {
			return false;
		}

		if (!$this->isSuperTypeOf(new IntersectionType([new ObjectWithoutClassType(), $callable]))->yes()) {
			return false;
		}

		if (!$this->isSuperTypeOf(new IntersectionType([new StringType(), new AccessoryNonFalsyStringType(), $callable]))->yes()) {
			return false;
		}

		$keys = [new ConstantIntegerType(0), new ConstantIntegerType(1)];
		$nonFalsyString = new IntersectionType([new StringType(), new AccessoryNonFalsyStringType()]);

		return $this->isSuperTypeOf(new IntersectionType([
			new ConstantArrayType($keys, [new ClassStringType(), $nonFalsyString], [2], isList: TrinaryLogic::createYes()),
			$callable,
		]))->yes()
			&& $this->isSuperTypeOf(new IntersectionType([
				new ConstantArrayType($keys, [new ObjectWithoutClassType(), $nonFalsyString], [2], isList: TrinaryLogic::createYes()),
				$callable,
			]))->yes();
	}

}
