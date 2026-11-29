<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\Accessory\HasOffsetValueType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\CompoundType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NonAcceptingNeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;
use function count;
use function sprintf;

/**
 * The array whose key declares a template its item type is written with, as
 * array<K of key-of<Config>, Config[K]> or class-string-map<T of Foo, T>, the
 * array<class-string<T>, T>: each of its entries is a key k with a value of the
 * item type that K is k in.
 *
 * It is read and written like the methods get<K>(K $key): V and set<K>(K $key, V $value)
 * with K inferred from the key alone: a key that tells what K is exactly, a constant
 * or another template, gives the item type for it. A key that does not, as a
 * class-string<Foo> that may name any subclass of Foo, gives the item type only
 * where K is read - the value of class-string-map<T of Foo, T> at it is a Foo -
 * and takes only a value that is of the item type whatever K is.
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/ArrayKeyTemplateHelper.cpp')]
final class ArrayKeyTemplateHelper
{

	/**
	 * A key with more constant values than this is not told apart value by value.
	 */
	private const FINITE_KEYS_LIMIT = 16;

	/**
	 * The template the key type declares for itself.
	 */
	public static function findTemplate(Type $keyType): ?TemplateType
	{
		if (!$keyType->hasTemplateOrLateResolvableType()) {
			return null;
		}

		foreach ($keyType->getReferencedTemplateTypes(TemplateTypeVariance::createInvariant()) as $reference) {
			$template = $reference->getType();
			if ($template->getScope()->isArrayKey()) {
				return $template;
			}
		}

		return null;
	}

	/**
	 * The key type with the template standing for its bound.
	 */
	public static function resolveKeyType(Type $keyType, TemplateType $template): Type
	{
		return self::substitute($keyType, $template, $template->getBound());
	}

	/**
	 * The value at a key of $offsetType, or at any key when it is null.
	 */
	public static function getValueType(Type $keyType, Type $itemType, TemplateType $template, ?Type $offsetType): Type
	{
		if ($offsetType === null) {
			return self::substituteWhereRead($itemType, $template, $template->getBound());
		}

		$values = [];
		foreach (self::splitByKnownTemplate($keyType, $template, $offsetType) as [$standin, $exact]) {
			$values[] = $exact
				? self::substitute($itemType, $template, $standin)
				: self::substituteWhereRead($itemType, $template, $standin);
		}

		return TypeCombinator::union(...$values);
	}

	/**
	 * Whether a value of $valueType may be written at a key of $offsetType.
	 */
	public static function acceptsValue(Type $keyType, Type $itemType, TemplateType $template, Type $offsetType, Type $valueType, bool $strictTypes): AcceptsResult
	{
		$result = AcceptsResult::createYes();
		foreach (self::splitByKnownTemplate($keyType, $template, $offsetType) as [$standin, $exact]) {
			$result = $result->and(self::substitute($itemType, $template, $exact ? $standin : $template->toArgument())->accepts($valueType, $strictTypes));
		}

		return $result;
	}

	/**
	 * Whether every value of $valueType is a value the array may have at a key of $offsetType.
	 */
	public static function isSuperTypeOfValue(Type $keyType, Type $itemType, TemplateType $template, Type $offsetType, Type $valueType): IsSuperTypeOfResult
	{
		$result = IsSuperTypeOfResult::createYes();
		foreach (self::splitByKnownTemplate($keyType, $template, $offsetType) as [$standin, $exact]) {
			$result = $result->and(self::substitute($itemType, $template, $exact ? $standin : $template->toArgument())->isSuperTypeOf($valueType));
		}

		return $result;
	}

	/**
	 * Whether an array whose key declares $template accepts the entries of $type.
	 */
	public static function acceptsEntries(ArrayType $array, TemplateType $template, Type $type, bool $strictTypes): AcceptsResult
	{
		if ($type instanceof CompoundType) {
			// what was written at a key of the array is what it is for that key, and the first thing a rejection names
			$result = AcceptsResult::createYes();
			foreach (TypeUtils::getAccessoryTypes($type) as $accessoryType) {
				if (!$accessoryType instanceof HasOffsetValueType) {
					continue;
				}

				$result = $result->and(self::acceptsEntry($array, $template, $accessoryType->getOffsetType(), $accessoryType->getValueType(), $strictTypes));
			}

			return $result->and($type->isAcceptedBy($array, $strictTypes));
		}

		if ($type instanceof ConstantArrayType) {
			$result = AcceptsResult::createYes();
			foreach ($type->getKeyTypes() as $i => $keyType) {
				$result = $result->and(self::acceptsEntry($array, $template, $keyType, $type->getValueTypes()[$i], $strictTypes));
			}

			$unsealed = ($type->isUnsealed()->yes() ? $type->getUnsealedDeclaredTypes() : null);
			if ($unsealed !== null) {
				$result = $result->and(self::acceptsEntry($array, $template, $unsealed[0], $unsealed[1], $strictTypes));
			}

			return $result;
		}

		if ($type instanceof ArrayType) {
			[$keyType, $valueType] = $type->getDeclaredTypes();

			return self::acceptsEntry($array, $template, $keyType, $valueType, $strictTypes);
		}

		return AcceptsResult::createNo();
	}

	private static function acceptsEntry(ArrayType $array, TemplateType $template, Type $keyType, Type $valueType, bool $strictTypes): AcceptsResult
	{
		[$declaredKeyType, $declaredItemType] = $array->getDeclaredTypes();
		[$keyType, $valueType] = self::getEntryTypes($keyType, $valueType);

		// a key is one of the array when it is one of its bound, whatever it tells K is
		$keyResult = $array->getKeyType()->accepts($keyType, $strictTypes);
		if ($keyResult->no()) {
			return new AcceptsResult($keyResult->result, [sprintf(
				'Array key type %s does not accept offset %s.',
				$array->getKeyType()->describe(VerbosityLevel::precise()),
				$keyType->describe(VerbosityLevel::precise()),
			)]);
		}

		$result = $keyResult->and(self::acceptsValue($declaredKeyType, $declaredItemType, $template, $keyType, $valueType, $strictTypes));
		if ($result->yes()) {
			return $result;
		}

		// the whole array the entry is in does not tell which entry it is
		$expectedType = self::getValueType($declaredKeyType, $declaredItemType, $template, $keyType);
		$verbosity = VerbosityLevel::getRecommendedLevelByType($expectedType, $valueType);
		$offset = sprintf(
			'Offset %s (%s) does not accept type %s',
			$keyType->describe(VerbosityLevel::precise()),
			$expectedType->describe($verbosity),
			$valueType->describe($verbosity),
		);
		if ($result->reasons === []) {
			return new AcceptsResult($result->result, [$offset . '.']);
		}

		return $result->decorateReasons(static fn (string $reason): string => $offset . ': ' . $reason);
	}

	/**
	 * Whether every entry of $type is one an array whose key declares $template may have.
	 */
	public static function isSuperTypeOfEntries(ArrayType $array, TemplateType $template, Type $type): IsSuperTypeOfResult
	{
		if ($type instanceof ConstantArrayType) {
			$result = IsSuperTypeOfResult::createYes();
			foreach ($type->getKeyTypes() as $i => $keyType) {
				$result = $result->and(self::isSuperTypeOfEntry($array, $template, $keyType, $type->getValueTypes()[$i]));
			}

			$unsealed = ($type->isUnsealed()->yes() ? $type->getUnsealedDeclaredTypes() : null);
			if ($unsealed !== null) {
				$result = $result->and(self::isSuperTypeOfEntry($array, $template, $unsealed[0], $unsealed[1]));
			}

			if ($result->no() && !$type->isIterableAtLeastOnce()->yes()) {
				// [] is of every array type
				return IsSuperTypeOfResult::createMaybe();
			}

			return $result;
		}

		if ($type instanceof ArrayType) {
			return self::isSuperTypeOfEntry($array, $template, ...$type->getDeclaredTypes());
		}

		if ($type instanceof CompoundType) {
			return $type->isSubTypeOf($array);
		}

		return IsSuperTypeOfResult::createNo();
	}

	private static function isSuperTypeOfEntry(ArrayType $array, TemplateType $template, Type $keyType, Type $valueType): IsSuperTypeOfResult
	{
		[$declaredKeyType, $declaredItemType] = $array->getDeclaredTypes();
		[$keyType, $valueType] = self::getEntryTypes($keyType, $valueType);

		return $array->getKeyType()->isSuperTypeOf($keyType)
			->and(self::isSuperTypeOfValue($declaredKeyType, $declaredItemType, $template, $keyType, $valueType));
	}

	/**
	 * The array $array, whose key declares $template, with $valueType written at $offsetType, when
	 * the value is what the item type is at that key: the array stays what it is.
	 */
	public static function writeEntry(ArrayType $array, TemplateType $template, Type $offsetType, Type $valueType): ?Type
	{
		[$declaredKeyType, $declaredItemType] = $array->getDeclaredTypes();
		$offsetType = $offsetType->toArrayKey();
		if (
			!$array->getKeyType()->isSuperTypeOf($offsetType)->yes()
			|| !self::isSuperTypeOfValue($declaredKeyType, $declaredItemType, $template, $offsetType, $valueType)->yes()
		) {
			return null;
		}

		if ($offsetType instanceof ConstantStringType || $offsetType instanceof ConstantIntegerType) {
			return TypeCombinator::intersect($array, new HasOffsetValueType($offsetType, $valueType), new NonEmptyArrayType());
		}

		return TypeCombinator::intersect($array, new NonEmptyArrayType());
	}

	/**
	 * The entries of another array, $offsetType => $valueType, with the template its
	 * own key declares, if any, standing for one and the same type in both: the item
	 * type of class-string-map<T of Bar, list<T>> is a list<T> of what its key names.
	 *
	 * @return array{Type, Type}
	 */
	public static function getEntryTypes(Type $offsetType, Type $valueType): array
	{
		$template = self::findTemplate($offsetType);
		if ($template === null) {
			return [$offsetType, $valueType];
		}

		$argument = $template->toArgument();

		return [self::substitute($offsetType, $template, $argument), self::substitute($valueType, $template, $argument)];
	}

	/**
	 * The key and value types of unsealed extras with the template the key declares, if any,
	 * standing for its bound.
	 *
	 * @param array{Type, Type} $entryTypes
	 * @return array{Type, Type}
	 */
	public static function getBoundEntryTypes(array $entryTypes): array
	{
		$template = self::findTemplate($entryTypes[0]);
		if ($template === null) {
			return $entryTypes;
		}

		return [self::resolveKeyType($entryTypes[0], $template), self::getValueType($entryTypes[0], $entryTypes[1], $template, null)];
	}

	/**
	 * The extras of either of two arrays: the declared ones of the array that has all
	 * the extras of the other one, the ones of the bounds otherwise.
	 *
	 * @param array{Type, Type} $a
	 * @param array{Type, Type} $b
	 * @return array{Type, Type}
	 */
	public static function unionEntryTypes(array $a, array $b): array
	{
		if (self::findTemplate($a[0]) !== null || self::findTemplate($b[0]) !== null) {
			$aArray = new ArrayType($a[0], $a[1]);
			$bArray = new ArrayType($b[0], $b[1]);
			if ($aArray->isSuperTypeOf($bArray)->yes()) {
				return $a;
			}
			if ($bArray->isSuperTypeOf($aArray)->yes()) {
				return $b;
			}

			// the same key with its template named otherwise keeps the template, with the values of both
			$renamed = self::withKeyTemplateOf($a, $b);
			if ($renamed !== null) {
				return [$a[0], TypeCombinator::union($a[1], $renamed[1])];
			}

			$a = self::getBoundEntryTypes($a);
			$b = self::getBoundEntryTypes($b);
		}

		return [TypeCombinator::union($a[0], $b[0]), TypeCombinator::union($a[1], $b[1])];
	}

	/**
	 * $b with the template its key declares replaced by the one of $a, when the keys are then the same.
	 *
	 * @param array{Type, Type} $a
	 * @param array{Type, Type} $b
	 * @return array{Type, Type}|null
	 */
	private static function withKeyTemplateOf(array $a, array $b): ?array
	{
		$aTemplate = self::findTemplate($a[0]);
		$bTemplate = self::findTemplate($b[0]);
		if ($aTemplate === null || $bTemplate === null || !$aTemplate->getBound()->equals($bTemplate->getBound())) {
			return null;
		}

		$keyType = self::substitute($b[0], $bTemplate, $aTemplate);
		if (!$keyType->equals($a[0])) {
			return null;
		}

		return [$keyType, self::substitute($b[1], $bTemplate, $aTemplate)];
	}

	/**
	 * The extras both of two arrays may have: the declared ones of the array whose extras
	 * the other one has all of, the ones of the bounds otherwise.
	 *
	 * @param array{Type, Type} $a
	 * @param array{Type, Type} $b
	 * @return array{Type, Type}
	 */
	public static function intersectEntryTypes(array $a, array $b): array
	{
		if (self::findTemplate($a[0]) !== null || self::findTemplate($b[0]) !== null) {
			$aArray = new ArrayType($a[0], $a[1]);
			$bArray = new ArrayType($b[0], $b[1]);
			if ($bArray->isSuperTypeOf($aArray)->yes()) {
				return $a;
			}
			if ($aArray->isSuperTypeOf($bArray)->yes()) {
				return $b;
			}

			$a = self::getBoundEntryTypes($a);
			$b = self::getBoundEntryTypes($b);
		}

		return [TypeCombinator::intersect($a[0], $b[0]), TypeCombinator::intersect($a[1], $b[1])];
	}

	/**
	 * What K is at a key of $offsetType: one standin per constant value of it, or
	 * one for all of it, with whether the standin is what K is exactly.
	 *
	 * @return list<array{Type, bool}>
	 */
	private static function splitByKnownTemplate(Type $keyType, TemplateType $template, Type $offsetType): array
	{
		$offsetType = $offsetType->toArrayKey();
		$finiteTypes = $offsetType->getFiniteTypes();
		if (count($finiteTypes) > 0 && count($finiteTypes) <= self::FINITE_KEYS_LIMIT) {
			$split = [];
			foreach ($finiteTypes as $finiteType) {
				$split[] = [self::inferStandin($keyType, $template, $finiteType), true];
			}

			return $split;
		}

		$standin = self::inferStandin($keyType, $template, $offsetType);
		if ($standin instanceof TemplateType) {
			return [[$standin, true]];
		}

		// a key that leaves K to a few constant values, as string for array<K of 'a'|'b', V>
		$finiteStandins = $standin->getFiniteTypes();
		if (count($finiteStandins) > 0 && count($finiteStandins) <= self::FINITE_KEYS_LIMIT) {
			$split = [];
			foreach ($finiteStandins as $finiteStandin) {
				$split[] = [$finiteStandin, true];
			}

			return $split;
		}

		return [[$standin, false]];
	}

	private static function inferStandin(Type $keyType, TemplateType $template, Type $offsetType): Type
	{
		$inferred = $keyType->inferTemplateTypes($offsetType)->getType($template->getName());
		if ($inferred === null || $inferred instanceof ErrorType || $inferred instanceof NeverType) {
			return $template->getBound();
		}

		if ($inferred instanceof TemplateType) {
			return $inferred;
		}

		$standin = TypeCombinator::intersect($template->getBound(), $inferred);
		if ($standin instanceof NeverType) {
			return $template->getBound();
		}

		return $standin;
	}

	private static function substitute(Type $type, TemplateType $template, Type $standin): Type
	{
		return TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($template, $standin): Type {
			if (self::isTemplate($type, $template)) {
				return $standin;
			}

			return self::resolveChanged($type, $traverse($type));
		});
	}

	/**
	 * A late-resolvable type resolves once the template in it is replaced; one the template
	 * is not in, as Data[Key] of the templates around it, stays as it is written.
	 */
	private static function resolveChanged(Type $type, Type $traversed): Type
	{
		if ($traversed === $type || !$traversed instanceof LateResolvableType) {
			return $traversed;
		}

		return TypeUtils::resolveLateResolvableTypes($traversed);
	}

	/**
	 * $type where only reading what K is gives $standin: a key that may be any of its
	 * subtypes leaves never where a value of K would be taken, as in callable(K): void.
	 */
	private static function substituteWhereRead(Type $type, TemplateType $template, Type $standin): Type
	{
		$references = $type->getReferencedTemplateTypes(TemplateTypeVariance::createCovariant());

		return TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($template, $standin, $references): Type {
			if (!self::isTemplate($type, $template)) {
				return self::resolveChanged($type, $traverse($type));
			}

			foreach ($references as $reference) {
				// identity tells apart the occurrences of the template, as in resolveTemplateTypes()
				if ($reference->getType() === $type && $reference->getPositionVariance()->contravariant()) {
					return new NonAcceptingNeverType();
				}
			}

			return $standin;
		});
	}

	private static function isTemplate(Type $type, TemplateType $template): bool
	{
		return $type instanceof TemplateType
			&& !$type->isArgument()
			&& $type->getName() === $template->getName()
			&& $type->getScope()->equals($template->getScope());
	}

}
