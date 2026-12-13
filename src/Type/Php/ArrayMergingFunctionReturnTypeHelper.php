<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\HasOffsetType;
use PHPStan\Type\Accessory\HasOffsetValueType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Generic\ArrayKeyTemplateHelper;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use function array_map;
use function count;
use function in_array;
use function is_int;
use function is_string;

/**
 * The return type of array_merge() and array_replace(). Both copy their arrays
 * into one, and a later array overwrites the string keys of an earlier one.
 * They differ in integer keys: array_merge() appends their values with new
 * keys, array_replace() keeps the keys and overwrites them like string keys.
 */
final class ArrayMergingFunctionReturnTypeHelper
{

	/** At most this many argument lists come from unpacked unions of constant arrays; more unpack like general arrays. */
	private const UNPACKED_ARGUMENT_LISTS_LIMIT = 16;

	public static function getType(FuncCall $functionCall, Scope $scope, bool $renumbersIntegerKeys): ?Type
	{
		$args = $functionCall->getArgs();

		if (!isset($args[0])) {
			return null;
		}

		// each list holds the arguments one member of the unpacked unions passes
		$argumentLists = [
			[
				'types' => [],
				'optional' => [],
				'repeated' => [],
			],
		];
		foreach ($args as $arg) {
			$argType = $scope->getType($arg->value);
			if (!$arg->unpack) {
				foreach ($argumentLists as $i => $argumentList) {
					$argumentLists[$i]['types'][] = $argType;
				}
				continue;
			}

			$constantArrays = $argType->getConstantArrays();
			if (
				$argType->isConstantArray()->yes()
				&& count($argumentLists) * count($constantArrays) <= self::UNPACKED_ARGUMENT_LISTS_LIMIT
				&& self::passArgumentsInKnownOrder($constantArrays)
			) {
				$newArgumentLists = [];
				foreach ($argumentLists as $argumentList) {
					foreach ($constantArrays as $constantArray) {
						$newArgumentList = $argumentList;
						foreach ($constantArray->getValueTypes() as $i => $valueType) {
							if ($constantArray->isOptionalKey($i)) {
								$newArgumentList['optional'][] = count($newArgumentList['types']);
							}
							$newArgumentList['types'][] = $valueType;
						}
						$newArgumentLists[] = $newArgumentList;
					}
				}
				$argumentLists = $newArgumentLists;
				continue;
			}

			// one argument stands for any number of arrays
			foreach ($argumentLists as $i => $argumentList) {
				$index = count($argumentList['types']);
				$argumentLists[$i]['types'][] = $argType->getIterableValueType();
				$argumentLists[$i]['repeated'][] = $index;
				if ($argType->isIterableAtLeastOnce()->yes()) {
					continue;
				}

				$argumentLists[$i]['optional'][] = $index;
			}
		}

		$types = [];
		foreach ($argumentLists as $argumentList) {
			$types[] = self::getTypeForArguments($argumentList['types'], $argumentList['optional'], $argumentList['repeated'], $renumbersIntegerKeys);
		}

		return TypeCombinator::union(...$types);
	}

	/**
	 * @param list<Type> $argTypes
	 * @param list<int> $optionalArgTypes
	 * @param list<int> $repeatedArgTypes arguments that stand for any number of arrays
	 */
	private static function getTypeForArguments(array $argTypes, array $optionalArgTypes, array $repeatedArgTypes, bool $renumbersIntegerKeys): Type
	{
		if ($renumbersIntegerKeys) {
			foreach ($repeatedArgTypes as $argIndex) {
				$argType = $argTypes[$argIndex];
				if ($argType->getIterableKeyType()->isString()->yes()) {
					continue;
				}

				// a shape cannot hold the integer keys that any number of arrays append
				$generalArgType = new ArrayType(self::renumberIntegerKeys($argType->getIterableKeyType()), $argType->getIterableValueType());
				if ($argType->isIterableAtLeastOnce()->yes()) {
					$generalArgType = TypeCombinator::intersect($generalArgType, new NonEmptyArrayType());
				}
				$argTypes[$argIndex] = $generalArgType;
			}
		}

		$allConstant = TrinaryLogic::createYes()->lazyAnd(
			$argTypes,
			static fn (Type $argType) => $argType->isConstantArray(),
		);

		if ($allConstant->yes()) {
			return self::getConstantArrayType($argTypes, $optionalArgTypes, $repeatedArgTypes, $renumbersIntegerKeys);
		}

		$offsetTypes = [];
		$nonConstantArrayWasUnpacked = false;
		$unsealedKeyTypes = [];
		$unsealedValueTypes = [];
		// what the arguments that may not come can add, kept apart so they do not trigger the rebuild
		$optionalKeyTypes = [];
		$optionalValueTypes = [];
		// Only switch to the unsealed-CAT result format when every CAT
		// input has explicit sealedness (`isUnsealed` is `Yes` or `No`,
		// i.e. bleeding-edge representation). Legacy CATs report
		// `Maybe` and must keep the original `HasOffsetType`-style
		// output to avoid changing the shape for non-bleeding-edge
		// users.
		$canRebuildAsUnsealedCat = true;
		foreach ($argTypes as $argType) {
			foreach ($argType->getConstantArrays() as $constantArray) {
				if ($constantArray->isUnsealed()->maybe()) {
					$canRebuildAsUnsealedCat = false;
					break 2;
				}
			}
		}
		foreach ($argTypes as $argIndex => $argType) {
			$isOptionalArg = in_array($argIndex, $optionalArgTypes, true);
			if ($isOptionalArg) {
				$optionalKeyType = $argType->getIterableKeyType();
				$optionalKeyTypes[] = $renumbersIntegerKeys && !$optionalKeyType->isString()->yes() ? self::renumberIntegerKeys($optionalKeyType) : $optionalKeyType;
				$optionalValueTypes[] = $argType->getIterableValueType();
			}

			$constArrays = $argType->getConstantArrays();
			if ($constArrays !== []) {
				foreach ($constArrays as $constantArray) {
					foreach ($constantArray->getKeyTypes() as $keyType) {
						if ($isOptionalArg) {
							// an argument that may not come can still overwrite the known offsets
							$key = $keyType->getValue();
							if (isset($offsetTypes[$key]) && !($renumbersIntegerKeys && is_int($key))) {
								$offsetTypes[$key] = [
									$offsetTypes[$key][0],
									TypeCombinator::union($offsetTypes[$key][1], $argType->getOffsetValueType($keyType)),
								];
							}
							continue;
						}

						$hasOffsetValue = TrinaryLogic::createFromBoolean($argType->hasOffsetValueType($keyType)->yes());
						$offsetTypes[$keyType->getValue()] = [
							$hasOffsetValue,
							$argType->getOffsetValueType($keyType),
						];
					}
				}
			} elseif ($canRebuildAsUnsealedCat) {
				$iterableValue = $argType->getIterableValueType();
				if (!$isOptionalArg) {
					$nonConstantArrayWasUnpacked = true;
					$unsealedKeyTypes[] = $argType->getIterableKeyType();
					$unsealedValueTypes[] = $iterableValue;
				}
				foreach ($offsetTypes as $key => [$hasOffsetValue, $offsetValueType]) {
					if ($renumbersIntegerKeys && is_int($key)) {
						// array_merge renumbers int keys instead of
						// overwriting them, so a later non-constant
						// input doesn't broaden a CAT's int-key value.
						continue;
					}
					// Existing offsets stay required (the sealed
					// input contributed them) but their value broadens
					// to include the unknown shape's iterable value —
					// the unknown shape might overwrite the offset.
					$offsetTypes[$key] = [
						$hasOffsetValue,
						TypeCombinator::union($offsetValueType, $iterableValue),
					];
				}
			} else {
				foreach ($offsetTypes as $key => [$hasOffsetValue]) {
					// more precise values-types will be calculated elsewhere.
					// just remember the offset key.
					$offsetTypes[$key] = [
						$hasOffsetValue->and(TrinaryLogic::createMaybe()),
						new MixedType(),
					];
				}
			}

			if ($isOptionalArg) {
				continue;
			}

			foreach (TypeUtils::getAccessoryTypes($argType) as $accessoryType) {
				if (
					!($accessoryType instanceof HasOffsetType)
					&& !($accessoryType instanceof HasOffsetValueType)
				) {
					continue;
				}

				$offsetType = $accessoryType->getOffsetType();
				$offsetTypes[$offsetType->getValue()] = [
					TrinaryLogic::createYes(),
					$argType->getOffsetValueType($offsetType),
				];
			}
		}

		$keyTypes = [];
		$valueTypes = [];
		$nonEmpty = false;
		$isList = true;
		$mayHaveIntegerKeysBefore = false;
		foreach ($argTypes as $key => $argType) {
			$keyType = $argType->getIterableKeyType();
			if ($renumbersIntegerKeys && !$keyType->isString()->yes()) {
				if ($mayHaveIntegerKeysBefore || !$argType->isList()->yes()) {
					// the integer keys are renumbered after the ones that come before them
					$keyType = self::renumberIntegerKeys($keyType);
				}
				$mayHaveIntegerKeysBefore = true;
			}
			$keyTypes[] = $keyType;
			$valueTypes[] = $argType->getIterableValueType();

			// renumbered integer keys make a list of any integer-keyed arrays
			$isListArg = $renumbersIntegerKeys ? (new IntegerType())->isSuperTypeOf($keyType)->yes() : $argType->isList()->yes();
			if (!$isListArg) {
				$isList = false;
			}

			if (in_array($key, $optionalArgTypes, true) || !$argType->isIterableAtLeastOnce()->yes()) {
				continue;
			}

			$nonEmpty = true;
		}

		$keyType = TypeCombinator::union(...$keyTypes);
		if ($keyType instanceof NeverType) {
			return new ConstantArrayType([], []);
		}

		// Non-constant unpack contributes an unknown shape: rebuild as
		// an unsealed CAT — explicit keys (from sealed inputs) on the
		// CAT side, the unknown shape's iterable key/value as the
		// unsealed slot. More idiomatic than the
		// `ArrayType ∩ HasOffsetValueType ∩ ...` form for the same
		// result.
		if ($nonConstantArrayWasUnpacked) {
			$builder = ConstantArrayTypeBuilder::createEmpty();
			$intKeyValuesFromCats = [];
			foreach ($offsetTypes as $key => [$hasOffsetValue, $offsetType]) {
				if ($renumbersIntegerKeys && is_int($key)) {
					// array_merge renumbers int keys. We can't track
					// what they become, so push their values into the
					// unsealed slot under an `int` key instead of
					// dropping them.
					if (!$hasOffsetValue->no()) {
						$intKeyValuesFromCats[] = $offsetType;
					}
					continue;
				}
				if ($hasOffsetValue->no()) {
					continue;
				}
				$builder->setOffsetValueType(self::createKeyType($key), $offsetType, !$hasOffsetValue->yes());
			}
			if ($intKeyValuesFromCats !== []) {
				$unsealedKeyTypes[] = new IntegerType();
				$unsealedValueTypes[] = TypeCombinator::union(...$intKeyValuesFromCats);
			}
			$builder->makeUnsealed(
				TypeCombinator::union(...$unsealedKeyTypes, ...$optionalKeyTypes),
				TypeCombinator::union(...$unsealedValueTypes, ...$optionalValueTypes),
			);
			$arrayType = $builder->getArray();
			if ($nonEmpty) {
				$arrayType = TypeCombinator::intersect($arrayType, new NonEmptyArrayType());
			}
			if ($isList) {
				$arrayType = TypeCombinator::intersect($arrayType, new AccessoryArrayListType());
			}

			return $arrayType;
		}

		$arrayType = new ArrayType(
			$keyType,
			TypeCombinator::union(...$valueTypes),
		);

		if ($nonEmpty) {
			$arrayType = TypeCombinator::intersect($arrayType, new NonEmptyArrayType());
		}
		if ($isList) {
			$arrayType = TypeCombinator::intersect($arrayType, new AccessoryArrayListType());
		}
		if ($offsetTypes !== []) {
			$knownOffsetValues = [];
			foreach ($offsetTypes as $key => [$hasOffsetValue, $offsetType]) {
				if ($renumbersIntegerKeys && is_int($key)) {
					// int keys will be appended and renumbered.
					// at this point we can't reason about them, because unknown arrays are in the mix.
					continue;
				}
				$keyType = self::createKeyType($key);

				if ($hasOffsetValue->yes()) {
					// the last known offset will overwrite previous values
					$hasOffsetType = new HasOffsetValueType(
						$keyType,
						$offsetType,
					);
				} elseif ($hasOffsetValue->maybe()) {
					$hasOffsetType = new HasOffsetType(
						$keyType,
					);
				} else {
					continue;
				}

				$knownOffsetValues[] = $hasOffsetType;
			}
			if ($knownOffsetValues !== []) {
				$arrayType = TypeCombinator::intersect($arrayType, ...$knownOffsetValues);
			}
		}

		return $arrayType;
	}

	/**
	 * @param array<int, Type> $argTypes constant arrays
	 * @param list<int> $optionalArgTypes
	 * @param list<int> $repeatedArgTypes arguments that stand for any number of arrays
	 */
	private static function getConstantArrayType(array $argTypes, array $optionalArgTypes, array $repeatedArgTypes, bool $renumbersIntegerKeys): Type
	{
		$newArrayBuilder = ConstantArrayTypeBuilder::createEmpty();
		if ($renumbersIntegerKeys) {
			$newArrayBuilder->makeKeyOrderKnown();
		} else {
			// the keys come in the order of the arrays, each one only where it first appears
			$keyOrderKnown = true;
			foreach ($argTypes as $argType) {
				$constantArrays = $argType->getConstantArrays();
				if (count($constantArrays) === 1 && $constantArrays[0]->isKeyOrderKnown()) {
					continue;
				}
				$keyOrderKnown = false;
			}
			if ($keyOrderKnown) {
				$newArrayBuilder->makeKeyOrderKnown();
			}
		}
		$unsealed = null;
		/** @var array<int|string, true> $placedKeys keys that an earlier argument surely has */
		$placedKeys = [];
		foreach ($argTypes as $argIndex => $argType) {
			$isOptionalArg = in_array($argIndex, $optionalArgTypes, true);

			if ($renumbersIntegerKeys) {
				$constantArrays = $argType->getConstantArrays();
				$renumberedArrays = array_map(static fn (ConstantArrayType $array): ConstantArrayType => $array->inRenumberingOrder(), $constantArrays);
				if ($renumberedArrays !== $constantArrays) {
					// the integer keys are renumbered in the order the array has them
					$argType = TypeCombinator::union(...$renumberedArrays);
				}
				foreach ($renumberedArrays as $renumberedArray) {
					if ($renumberedArray->isKeyOrderKnown()) {
						continue;
					}

					$newArrayBuilder->forgetKeyOrder();
				}
			}

			/** @var array<int|string, ConstantIntegerType|ConstantStringType> $keyTypes */
			$keyTypes = [];
			foreach ($argType->getConstantArrays() as $constantArray) {
				foreach ($constantArray->getKeyTypes() as $keyType) {
					$keyTypes[$keyType->getValue()] = $keyType;
				}
				if (!$constantArray->isUnsealed()->yes()) {
					continue;
				}

				$unsealedTypes = $constantArray->getUnsealedDeclaredTypes();
				if ($unsealedTypes === null) {
					continue;
				}

				if ($renumbersIntegerKeys) {
					// the int keys are renumbered, which then are not what a template the key declares was
					$boundUnsealedTypes = $constantArray->getUnsealedTypes();
					if ($boundUnsealedTypes !== null && !$boundUnsealedTypes[0]->isString()->yes()) {
						$unsealedTypes = $boundUnsealedTypes;
					}
				}

				$unsealed = $unsealed === null ? $unsealedTypes : ArrayKeyTemplateHelper::unionEntryTypes($unsealed, $unsealedTypes);
			}

			if (in_array($argIndex, $repeatedArgTypes, true)) {
				$newKeyCount = 0;
				foreach ($keyTypes as $key => $keyType) {
					if (isset($placedKeys[$key])) {
						continue;
					}
					$newKeyCount++;
				}
				if ($newKeyCount > 1) {
					// arrays of different shapes can come in any order, and bring their keys in that order
					$newArrayBuilder->forgetKeyOrder();
				}
			}

			foreach ($keyTypes as $keyType) {
				if (!$isOptionalArg && $argType->hasOffsetValueType($keyType)->yes()) {
					$placedKeys[$keyType->getValue()] = true;
				}
				$newArrayBuilder->setOffsetValueType(
					// a null offset appends the value with the next integer key
					$renumbersIntegerKeys && $keyType instanceof ConstantIntegerType ? null : $keyType,
					$argType->getOffsetValueType($keyType),
					$isOptionalArg || !$argType->hasOffsetValueType($keyType)->yes(),
				);
			}
		}

		if ($unsealed !== null) {
			// Union all input unsealed slots — extras can come from
			// any of the input arrays at otherwise-unmentioned keys.
			$newArrayBuilder->makeUnsealed($unsealed[0], $unsealed[1]);
		}

		return $newArrayBuilder->getArray();
	}

	/**
	 * Whether unpacking passes the values of each array one by one in the order the type lists them.
	 *
	 * @param list<ConstantArrayType> $constantArrays
	 */
	private static function passArgumentsInKnownOrder(array $constantArrays): bool
	{
		foreach ($constantArrays as $constantArray) {
			if (!$constantArray->isKeyOrderKnown() || $constantArray->isUnsealed()->yes()) {
				return false;
			}
		}

		return true;
	}

	private static function renumberIntegerKeys(Type $keyType): Type
	{
		$integerKeyType = TypeCombinator::intersect($keyType, new IntegerType());
		if ($integerKeyType instanceof NeverType || $integerKeyType->equals(new IntegerType())) {
			// any integer key, as of a plain array, can stay as it is
			return $keyType;
		}

		return TypeCombinator::union(
			TypeCombinator::remove($keyType, new IntegerType()),
			IntegerRangeType::fromInterval(0, null),
		);
	}

	/**
	 * @param int|string $key
	 * @return ConstantIntegerType|ConstantStringType
	 */
	private static function createKeyType($key): Type
	{
		return is_string($key) ? new ConstantStringType($key) : new ConstantIntegerType($key);
	}

}
