<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PhpParser\Node\ComplexType;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\Callables\CallableParametersAcceptor;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\Type\UnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedPropertyPrototypeReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeReference;
use PHPStan\Type\Generic\TemplateTypeVariance;

/**
 * Represents a PHPStan type in the type system.
 *
 * This is the central interface of PHPStan's type system. Every type that PHPStan
 * can reason about implements this interface — from simple scalars like StringType
 * to complex generics like GenericObjectType.
 *
 * Each Type knows what it accepts, what is a supertype of it, what properties/methods/constants
 * it has, what operations it supports, and how to describe itself for error messages.
 *
 * Important: Never use `instanceof` to check types. For example, `$type instanceof StringType`
 * will miss union types, intersection types with accessory types, and other composite forms.
 * Always use the `is*()` methods or `isSuperTypeOf()` instead:
 *
 * ```php
 * // Wrong:
 * if ($type instanceof StringType) { ... }
 *
 * // Correct:
 * if ($type->isString()->yes()) { ... }
 * ```
 *
 * @api
 * @api-do-not-implement
 * @see https://phpstan.org/developing-extensions/type-system
 */
#[ReferencedByTurboExtension(key: 'type')]
interface Type
{

	/**
	 * Returns all class names referenced anywhere in this type, recursively
	 * (including generic arguments, callable signatures, etc.).
	 *
	 * @see Type::getObjectClassNames() for only direct object type class names
	 *
	 * @return list<non-empty-string>
	 */
	public function getReferencedClasses(): array;

	/**
	 * Returns class names of the object types this type directly represents.
	 * Unlike getReferencedClasses(), excludes classes in generic arguments, etc.
	 *
	 * @return list<non-empty-string>
	 */
	public function getObjectClassNames(): array;

	/** @return list<ClassReflection> */
	public function getObjectClassReflections(): array;

	/**
	 * Return class-string<Foo> for object type Foo.
	 */
	public function getClassStringType(): Type;

	/**
	 * Returns the object type for a class-string or literal class name string.
	 * For non-class-string types, returns ErrorType.
	 */
	public function getClassStringObjectType(): Type;

	/**
	 * Like getClassStringObjectType(), but also returns object types as-is.
	 * Used for `$classOrObject::method()` where the left side can be either.
	 */
	public function getObjectTypeOrClassStringObjectType(): Type;

	public function isObject(): TrinaryLogic;

	public function isEnum(): TrinaryLogic;

	/** @return list<ArrayType|ConstantArrayType> */
	public function getArrays(): array;

	/**
	 * Only ConstantArrayType instances (array shapes with known keys).
	 *
	 * @return list<ConstantArrayType>
	 */
	public function getConstantArrays(): array;

	/** @return list<ConstantStringType> */
	public function getConstantStrings(): array;

	/**
	 * Unlike isSuperTypeOf(), accepts() takes into account PHP's implicit type coercion.
	 * With $strictTypes = false, int is accepted by float, and Stringable objects are
	 * accepted by string.
	 */
	public function accepts(Type $type, bool $strictTypes): AcceptsResult;

	/**
	 * "Does every value of $type belong to $this type?"
	 *
	 * Preferable to instanceof checks because it correctly handles
	 * union types, intersection types, and all other composite types.
	 */
	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult;

	public function equals(Type $type): bool;

	public function describe(VerbosityLevel $level): string;

	public function canAccessProperties(): TrinaryLogic;

	/** @deprecated Use hasInstanceProperty or hasStaticProperty instead */
	public function hasProperty(string $propertyName): TrinaryLogic;

	/** @deprecated Use getInstanceProperty or getStaticProperty instead */
	public function getProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection;

	/** @deprecated Use getUnresolvedInstancePropertyPrototype or getUnresolvedStaticPropertyPrototype instead */
	public function getUnresolvedPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection;

	public function hasInstanceProperty(string $propertyName): TrinaryLogic;

	public function getInstanceProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection;

	/**
	 * Unlike getInstanceProperty(), this defers template type resolution.
	 * Use getInstanceProperty() in most rule implementations.
	 */
	public function getUnresolvedInstancePropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection;

	public function hasStaticProperty(string $propertyName): TrinaryLogic;

	public function getStaticProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection;

	public function getUnresolvedStaticPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection;

	public function canCallMethods(): TrinaryLogic;

	public function hasMethod(string $methodName): TrinaryLogic;

	public function getMethod(string $methodName, ClassMemberAccessAnswerer $scope): ExtendedMethodReflection;

	/**
	 * Unlike getMethod(), this defers template type and static type resolution.
	 * Use getMethod() in most rule implementations.
	 */
	public function getUnresolvedMethodPrototype(string $methodName, ClassMemberAccessAnswerer $scope): UnresolvedMethodPrototypeReflection;

	public function canAccessConstants(): TrinaryLogic;

	public function hasConstant(string $constantName): TrinaryLogic;

	public function getConstant(string $constantName): ClassConstantReflection;

	public function isIterable(): TrinaryLogic;

	public function isIterableAtLeastOnce(): TrinaryLogic;

	/**
	 * Returns the count of elements as a Type (typically IntegerRangeType).
	 */
	public function getArraySize(): Type;

	/**
	 * Works for both arrays and Traversable objects.
	 */
	public function getIterableKeyType(): Type;

	/** The type of the first key; the union of the keys when their order is not known. */
	public function getFirstIterableKeyType(): Type;

	/** The type of the last key; the union of the keys when their order is not known. */
	public function getLastIterableKeyType(): Type;

	public function getIterableValueType(): Type;

	/** The type of the first value; the union of the values when the order of the keys is not known. */
	public function getFirstIterableValueType(): Type;

	/** The type of the last value; the union of the values when the order of the keys is not known. */
	public function getLastIterableValueType(): Type;

	public function isArray(): TrinaryLogic;

	public function isConstantArray(): TrinaryLogic;

	/**
	 * An oversized array is a constant array shape that grew too large to track
	 * precisely and was degraded to a generic array type.
	 */
	public function isOversizedArray(): TrinaryLogic;

	/**
	 * A list is an array with sequential integer keys starting from 0 with no gaps.
	 */
	public function isList(): TrinaryLogic;

	public function isOffsetAccessible(): TrinaryLogic;

	/**
	 * Whether accessing a non-existent offset is safe (won't cause errors).
	 * Unlike isOffsetAccessible() which checks if offset access is supported at all.
	 */
	public function isOffsetAccessLegal(): TrinaryLogic;

	public function hasOffsetValueType(Type $offsetType): TrinaryLogic;

	public function getOffsetValueType(Type $offsetType): Type;

	/**
	 * May add a new key. When $offsetType is null, appends (like $a[] = $value).
	 *
	 * @see Type::setExistingOffsetValueType() for modifying an existing key without widening
	 *
	 * @param bool $unionValues Ignored, the written value is always unioned with the existing values. Will be removed in 3.0.
	 */
	public function setOffsetValueType(?Type $offsetType, Type $valueType, bool $unionValues = true): Type;

	/**
	 * Unlike setOffsetValueType(), assumes the key already exists.
	 * Preserves the array shape and list type.
	 */
	public function setExistingOffsetValueType(Type $offsetType, Type $valueType): Type;

	public function unsetOffset(Type $offsetType): Type;

	/** Models array_keys($array, $searchValue, $strict). */
	public function getKeysArrayFiltered(Type $filterValueType, TrinaryLogic $strict): Type;

	/** Models array_keys($array). */
	public function getKeysArray(): Type;

	/** Models array_values($array). */
	public function getValuesArray(): Type;

	/** Models array_chunk($array, $length, $preserveKeys). */
	public function chunkArray(Type $lengthType, TrinaryLogic $preserveKeys): Type;

	/** Models array_fill_keys($keys, $value). */
	public function fillKeysArray(Type $valueType): Type;

	/** Models array_flip($array). */
	public function flipArray(): Type;

	/** Models array_intersect_key($array, ...$otherArrays). */
	public function intersectKeyArray(Type $otherArraysType): Type;

	/** Models array_pop() effect on the array. */
	public function popArray(): Type;

	/** Models array_reverse($array, $preserveKeys). */
	public function reverseArray(TrinaryLogic $preserveKeys): Type;

	/** Models array_search($needle, $array, $strict). */
	public function searchArray(Type $needleType, ?TrinaryLogic $strict = null): Type;

	/** Models array_shift() effect on the array. */
	public function shiftArray(): Type;

	/**
	 * Models shuffle() effect on the array. Result is always a list.
	 *
	 * It's also used to model array after  `sort` / `rsort` / `usort` calls.
	 */
	public function shuffleArray(): Type;

	/** Models array_slice($array, $offset, $length, $preserveKeys). */
	public function sliceArray(Type $offsetType, Type $lengthType, TrinaryLogic $preserveKeys): Type;

	/** Models array_splice() effect on the array (the modified array, not the removed portion). */
	public function spliceArray(Type $offsetType, Type $lengthType, Type $replacementType): Type;

	/**
	 * Narrows a list-shaped array type to "size lies in $sizeType" — the
	 * type-system equivalent of `count($list) === N` / `count($list) >= N`
	 * / `count($list) in [N, M]`. Used by `TypeSpecifier` when specifying
	 * types for `count()` comparisons; the call site is responsible for
	 * gating on outer list-ness, so each implementation may assume it's
	 * narrowing a list shape.
	 *
	 * `$sizeType` is expected to be a `ConstantIntegerType` (exact size) or
	 * an `IntegerRangeType` (a min/max bound). Concrete implementations
	 * (`ConstantArrayType`, `ArrayType`) rebuild the array with a required
	 * prefix `[0, min)` and an optional middle `[min, max)` (when `max` is
	 * set), or extend with `HasOffsetValueType` accessories when the upper
	 * bound is unbounded. Non-array types return `ErrorType`.
	 */
	public function truncateListToSize(Type $sizeType): Type;

	/**
	 * Downgrades the list-ness of the array from `Yes` to `Maybe` (e.g. for
	 * `asort`/`uksort`/etc. which preserve keys but break list ordering).
	 * Other shape information (keys, values, accessories like NonEmpty) is
	 * preserved.
	 */
	public function makeListMaybe(): Type;

	/**
	 * Models "same keys, every value transformed" (e.g. `array_walk`,
	 * `array_map($cb, $a)`, `preg_replace*` over an array subject). Keys
	 * and accessories like list-ness / non-emptiness are preserved.
	 *
	 * @param callable(Type): Type $cb
	 */
	public function mapValueType(callable $cb): Type;

	/**
	 * Replaces the iterable key type via `$cb($currentKeyType)`. For
	 * `ArrayType` rewrites the key type wholesale; for `ConstantArrayType`
	 * the explicit keys (which are already precise constants) are preserved
	 * — pass-through, matching the prior `TypeTraverser`-based callers.
	 * Used to widen / narrow the key type after a foreach narrowed `$key`
	 * via `is_int($key)` / `is_string($key)` checks.
	 *
	 * @param callable(Type): Type $cb
	 */
	public function mapKeyType(callable $cb): Type;

	/**
	 * Marks every explicit key in a `ConstantArrayType` as optional (the
	 * shape can have any subset of the original keys). For non-`CAT` arrays
	 * this is a no-op — they already model arbitrary subsets. Used by
	 * `preg_replace*` over array subjects, where the callback can drop
	 * entries.
	 */
	public function makeAllArrayKeysOptional(): Type;

	/**
	 * Models `array_change_key_case($a, $case)`. String keys are case-folded
	 * (constant ones to a specific value, general ones via accessories);
	 * non-string keys, values, accessories and list-ness are preserved.
	 * `$case` matches PHP's `CASE_LOWER` / `CASE_UPPER`; `null` means the
	 * case is non-constant and the result is the union of both folds.
	 */
	public function changeKeyCaseArray(?int $case): Type;

	/**
	 * Models `array_filter($a)` (no callback): drops entries whose value is
	 * definitely falsey, marks possibly-falsey entries optional, keeps
	 * definitely-truthy entries unchanged. Keys are preserved; list-ness
	 * is downgraded since gaps may appear.
	 */
	public function filterArrayRemovingFalsey(): Type;

	/** @return list<EnumCaseObjectType> */
	public function getEnumCases(): array;

	/**
	 * Returns the single enum case this type represents, or null if not exactly one case.
	 */
	public function getEnumCaseObject(): ?EnumCaseObjectType;

	/**
	 * Returns a list of finite values this type can take.
	 *
	 * Examples:
	 *
	 * - for bool: [true, false]
	 * - for int<0, 3>: [0, 1, 2, 3]
	 * - for enums: list of enum cases
	 * - for scalars: the scalar itself
	 *
	 * For infinite types it returns an empty array.
	 *
	 * @return list<Type>
	 */
	public function getFiniteTypes(): array;

	/**
	 * Models the ** operator.
	 *
	 * @deprecated Use arithmeticPower() instead.
	 */
	public function exponentiate(Type $exponent): Type;

	/**
	 * Models the + operator on numbers. The operators of these methods return ErrorType
	 * for an invalid operation, they do not call OperatorTypeSpecifyingExtensions.
	 */
	public function arithmeticAdd(Type $right, PhpVersion $phpVersion): Type;

	/** Models the - operator. */
	public function arithmeticSubtract(Type $right, PhpVersion $phpVersion): Type;

	/** Models the * operator. */
	public function arithmeticMultiply(Type $right, PhpVersion $phpVersion): Type;

	/** Models the / operator. */
	public function arithmeticDivide(Type $right, PhpVersion $phpVersion): Type;

	/** Models intdiv(). */
	public function arithmeticIntDivide(Type $right, PhpVersion $phpVersion): Type;

	/** Models the % operator. */
	public function arithmeticModulo(Type $right, PhpVersion $phpVersion): Type;

	/** Models the ** operator. */
	public function arithmeticPower(Type $exponent, PhpVersion $phpVersion): Type;

	/** Models the unary - operator. */
	public function arithmeticNegate(PhpVersion $phpVersion): Type;

	/** Models the & operator. */
	public function bitwiseAnd(Type $right, PhpVersion $phpVersion): Type;

	/** Models the | operator. */
	public function bitwiseOr(Type $right, PhpVersion $phpVersion): Type;

	/** Models the ^ operator. */
	public function bitwiseXor(Type $right, PhpVersion $phpVersion): Type;

	/** Models the << operator. */
	public function bitwiseShiftLeft(Type $right, PhpVersion $phpVersion): Type;

	/** Models the >> operator. */
	public function bitwiseShiftRight(Type $right, PhpVersion $phpVersion): Type;

	/** Models the . operator. */
	public function stringConcatenate(Type $right, PhpVersion $phpVersion): Type;

	/** Models the + operator on arrays. */
	public function arrayUnion(Type $right, PhpVersion $phpVersion): Type;

	public function isCallable(): TrinaryLogic;

	/** @return list<CallableParametersAcceptor> */
	public function getCallableParametersAcceptors(ClassMemberAccessAnswerer $scope): array;

	public function isCloneable(): TrinaryLogic;

	/** Models the (bool) cast. */
	public function toBoolean(): BooleanType;

	/** Models numeric coercion for arithmetic operators. */
	public function toNumber(): Type;

	/**
	 * The intervals of the numbers this type holds, or null when it can hold
	 * anything but an int or a float. Unlike toNumber() it converts nothing:
	 * call it on toNumber() for the numbers an operand stands for.
	 */
	public function toNumberSet(): ?NumberSet;

	/**
	 * The numbers this type holds when it is exactly the union of them: int,
	 * float and their ranges and constants. Null for any other type, a template
	 * of a number type included, which stands for a type and not its values.
	 */
	public function toExactNumberSet(): ?NumberSet;

	/**
	 * The values this type holds, by the kinds of values PHP's operators tell apart.
	 * A union of types is the union of their sets, an intersection their intersection.
	 */
	public function toValueSet(): ValueSet;

	/**
	 * The kinds of values this type may hold, as TypeKind bits: a bit can be
	 * set for a kind the type holds no value of, never the other way round.
	 * Unions OR the masks of their members, intersections AND them.
	 *
	 * @return int-mask-of<TypeKind::*>
	 */
	public function getKindMask(): int;

	/** Models the bitwise-not (`~$x`) operator. Returns `ErrorType` for types where `~` is undefined. */
	public function toBitwiseNotType(): Type;

	/**
	 * Models `get_class($x)`'s return type per leaf: definite objects yield
	 * their `class-string` projection, definite non-objects yield `false`,
	 * and possibly-objects yield the union of both.
	 */
	public function toGetClassResultType(): Type;

	/**
	 * Models the type of `$x::class`. For known final classes the literal
	 * class name is returned; for everything else an
	 * `IntersectionType[ClassString<X>, AccessoryLiteralStringType]`.
	 * `NullType` passes through (mirrors PHP's nullsafe `::class` semantics).
	 * `ReflectionProvider` is needed for the final-class lookup.
	 */
	public function toClassConstantType(ReflectionProvider $reflectionProvider): Type;

	/**
	 * Projects a class-name-or-object `Type` (the right-hand side of
	 * `$x instanceof <expr>`) to the `ObjectType` it should be compared
	 * against. Constant class strings collapse to their `ObjectType`
	 * exactly; everything kept symbolically (object class names,
	 * `class-string<X>`) carries an uncertainty flag so the caller can
	 * fall back to `BooleanType` instead of a definite yes/no.
	 */
	public function toObjectTypeForInstanceofCheck(): ClassNameToObjectTypeResult;

	/**
	 * Projects a class-name-or-object `Type` (the second argument of
	 * `is_a($x, $class, $allow_string)`) to the `ObjectType` to narrow
	 * `$x` against. When `$allowString` is true, the `is_a()` result also
	 * keeps the original class-string accepted alongside the object.
	 * `$allowSameClass` controls whether matching the input's own class
	 * collapses to `NeverType` for final classes (the call site's
	 * "always-true" suppression).
	 */
	public function toObjectTypeForIsACheck(Type $objectOrClassType, bool $allowString, bool $allowSameClass): ClassNameToObjectTypeResult;

	/** Models the (int) cast. */
	public function toInteger(): Type;

	/** Models the (float) cast. */
	public function toFloat(): Type;

	/** Models the (string) cast. */
	public function toString(): Type;

	/** Models the (array) cast. */
	public function toArray(): Type;

	/**
	 * Models PHP's implicit array key coercion: floats truncated to int,
	 * booleans become 0/1, null becomes '', numeric strings become int.
	 */
	public function toArrayKey(): Type;

	/**
	 * Returns how this type might change when passed to a typed parameter
	 * or assigned to a typed property.
	 *
	 * With $strictTypes = true: int widens to int|float (since int is accepted
	 * by float parameters in strict mode).
	 * With $strictTypes = false: additional coercions apply, e.g. Stringable
	 * objects are accepted by string parameters.
	 *
	 * Used internally to determine what types a value might be coerced to
	 * when checking parameter acceptance.
	 */
	public function toCoercedArgumentType(bool $strictTypes): self;

	public function isSmallerThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic;

	public function isSmallerThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic;

	/**
	 * Is Type of a known constant value? Includes literal strings, integers, floats, true, false, null, and array shapes.
	 *
	 * Unlike isConstantScalarValue(), this also returns yes for constant array types (array shapes
	 * with known keys and values). Use this when you need to detect any constant value including arrays.
	 */
	public function isConstantValue(): TrinaryLogic;

	/**
	 * Is Type of a known constant scalar value? Includes literal strings, integers, floats, true, false, and null.
	 *
	 * Unlike isConstantValue(), this does NOT return yes for array shapes.
	 * Use this when you specifically need scalar constants only.
	 */
	public function isConstantScalarValue(): TrinaryLogic;

	/** @return list<ConstantScalarType> */
	public function getConstantScalarTypes(): array;

	/** @return list<int|float|string|bool|null> */
	public function getConstantScalarValues(): array;

	public function isNull(): TrinaryLogic;

	public function isTrue(): TrinaryLogic;

	public function isFalse(): TrinaryLogic;

	public function isBoolean(): TrinaryLogic;

	public function isFloat(): TrinaryLogic;

	public function isInteger(): TrinaryLogic;

	public function isString(): TrinaryLogic;

	public function isNumericString(): TrinaryLogic;

	/**
	 * When isDecimalIntegerString() returns yes(), the type
	 * is guaranteed to be cast to an integer in an array key.
	 * Examples of constant values covered by this type: "0", "1", "1234", "-1"
	 *
	 * When isDecimalIntegerString() returns no(), the type represents strings containing non-decimal integers and other text.
	 * These are guaranteed to stay as string in an array key.
	 * Examples of constant values covered by this type: "+1", "00", "18E+3", "1.2", "1,3", "foo"
	 */
	public function isDecimalIntegerString(): TrinaryLogic;

	public function isNonEmptyString(): TrinaryLogic;

	/**
	 * Non-falsy string is a non-empty string that is also not '0'.
	 * Stricter subset of non-empty-string.
	 */
	public function isNonFalsyString(): TrinaryLogic;

	/**
	 * A literal-string is a string composed entirely from string literals
	 * in the source code (not from user input). Used for SQL injection prevention.
	 */
	public function isLiteralString(): TrinaryLogic;

	/**
	 * The strings this type holds as StringRefinement cells, when they are
	 * exactly the strings of those cells: string and the conjunctions of its
	 * accessory types. Null for any other type, a constant string included.
	 *
	 * @return int-mask-of<StringRefinement::*>|null
	 */
	public function getStringRefinement(): ?int;

	public function isLowercaseString(): TrinaryLogic;

	public function isUppercaseString(): TrinaryLogic;

	public function isClassString(): TrinaryLogic;

	public function isVoid(): TrinaryLogic;

	public function isScalar(): TrinaryLogic;

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType;

	/**
	 * The values this type can be loosely equal to: `$this == $x` is false for any $x outside of it.
	 * The true branch of a `==` narrows the other side by intersecting with it.
	 */
	public function getPossiblyLooselyEqualType(PhpVersion $phpVersion): Type;

	/**
	 * The values this type is always loosely equal to: `$this == $x` is true for any $x of it.
	 * The false branch of a `==` narrows the other side by removing it.
	 */
	public function getAlwaysLooselyEqualType(PhpVersion $phpVersion): Type;

	/**
	 * Type narrowing methods for comparison operators.
	 * For example, for ConstantIntegerType(5), getSmallerType() returns int<min, 4>.
	 */
	public function getSmallerType(PhpVersion $phpVersion): Type;

	public function getSmallerOrEqualType(PhpVersion $phpVersion): Type;

	public function getGreaterType(PhpVersion $phpVersion): Type;

	public function getGreaterOrEqualType(PhpVersion $phpVersion): Type;

	/**
	 * Returns actual template type for a given object.
	 *
	 * For example, with a class `Foo` that declares `@template T`:
	 *
	 * ```php
	 * // $fooType is Foo<int>
	 * $t = $fooType->getTemplateType(Foo::class, 'T');
	 * $t->isInteger(); // yes
	 * ```
	 *
	 * Returns ErrorType in case of a missing type.
	 *
	 * @param class-string $ancestorClassName
	 */
	public function getTemplateType(string $ancestorClassName, string $templateTypeName): Type;

	/**
	 * Infers the real types of TemplateTypes found in $this, based on
	 * the received Type. E.g. if $this is array<T> and $receivedType
	 * is array<int>, infers T = int.
	 */
	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap;

	/**
	 * Returns the template types referenced by this Type, recursively.
	 *
	 * The return value is a list of TemplateTypeReferences, who contain the
	 * referenced template type as well as the variance position in which it was
	 * found.
	 *
	 * For example, calling this on array<Foo<T>,Bar> (with T a template type)
	 * will return one TemplateTypeReference for the type T.
	 *
	 * @param TemplateTypeVariance $positionVariance The variance position in
	 *                                               which the receiver type was
	 *                                               found.
	 *
	 * @return list<TemplateTypeReference>
	 */
	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array;

	/** Models abs(). */
	public function toAbsoluteNumber(): Type;

	/**
	 * Returns a new instance with all inner types mapped through $cb.
	 * Returns the same instance if inner types did not change.
	 *
	 * Not used directly — use TypeTraverser::map() instead.
	 *
	 * @param callable(Type):Type $cb
	 */
	public function traverse(callable $cb): Type;

	/**
	 * Like traverse(), but walks two types simultaneously.
	 *
	 * Not used directly — use SimultaneousTypeTraverser::map() instead.
	 *
	 * @param callable(Type $left, Type $right): Type $cb
	 */
	public function traverseSimultaneously(Type $right, callable $cb): Type;

	public function toPhpDocNode(): TypeNode;

	/**
	 * The native PHP type declaration for this type at the given position,
	 * widened to what the position allows, e.g. non-empty-string to string.
	 * Returns null when the type cannot be declared natively there.
	 *
	 * @return Identifier|Name|ComplexType|null
	 */
	public function toNativePhpTypeNode(NativeTypePosition $position);

	/** @see TypeCombinator::remove() */
	public function tryRemove(Type $typeToRemove): ?Type;

	/**
	 * The union with the other type as this type alone, when this type absorbs
	 * it by more than being its supertype, such as `mixed~int|1` being
	 * `mixed~(int<min, 0>|int<2, max>)`. Null when it does not; TypeCombinator::union()
	 * asks the other type the same.
	 */
	public function tryUnion(Type $otherType): ?Type;

	/**
	 * The intersection with the other type as one type, when this type knows it
	 * better than as the subtype of the two, such as `Foo & object~Bar` being
	 * `Foo~Bar`. Null when it does not; TypeCombinator::intersect() asks the
	 * other type the same, and asks both before it drops supertypes. A type that
	 * compares the two to find out may return the one the other holds instead.
	 */
	public function tryIntersect(Type $otherType): ?Type;

	/**
	 * Removes constant value information. E.g. 'foo' -> string, 1 -> int.
	 * Used when types become too complex to track precisely (e.g. loop iterations).
	 */
	public function generalize(GeneralizePrecision $precision): Type;

	/**
	 * Performance optimization to skip template resolution when no templates are present.
	 */
	public function hasTemplateOrLateResolvableType(): bool;

	/**
	 * Whether an UnresolvedTemplateArgumentType occurs anywhere in the type:
	 * a template argument that is still being inferred.
	 */
	public function hasUnresolvedTemplateArgumentType(): bool;

}
