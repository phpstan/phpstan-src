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
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use function array_keys;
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

	public static function getType(FuncCall $functionCall, Scope $scope, bool $renumbersIntegerKeys): ?Type
	{
		$args = $functionCall->getArgs();

		if (!isset($args[0])) {
			return null;
		}

		$argTypes = [];
		$optionalArgTypes = [];
		foreach ($args as $arg) {
			$argType = $scope->getType($arg->value);

			if ($arg->unpack) {
				$startIndex = count($argTypes);

				if ($argType->isConstantArray()->yes()) {
					foreach ($argType->getConstantArrays() as $constantArray) {
						foreach ($constantArray->getValueTypes() as $valueType) {
							$argTypes[] = $valueType;
						}
					}
				} else {
					$argTypes[] = $argType->getIterableValueType();
				}

				if (!$argType->isIterableAtLeastOnce()->yes()) {
					for ($i = $startIndex; $i < count($argTypes); $i++) {
						$optionalArgTypes[] = $i;
					}
				}
			} else {
				$argTypes[] = $argType;
			}
		}

		$allConstant = TrinaryLogic::createYes()->lazyAnd(
			$argTypes,
			static fn (Type $argType) => $argType->isConstantArray(),
		);

		if ($allConstant->yes()) {
			return self::getConstantArrayType($argTypes, $optionalArgTypes, $renumbersIntegerKeys);
		}

		$offsetTypes = [];
		$nonConstantArrayWasUnpacked = false;
		$unsealedKeyTypes = [];
		$unsealedValueTypes = [];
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
			if (in_array($argIndex, $optionalArgTypes, true)) {
				continue;
			}

			$constArrays = $argType->getConstantArrays();
			if ($constArrays !== []) {
				foreach ($constArrays as $constantArray) {
					foreach ($constantArray->getKeyTypes() as $keyType) {
						$hasOffsetValue = TrinaryLogic::createFromBoolean($argType->hasOffsetValueType($keyType)->yes());
						$offsetTypes[$keyType->getValue()] = [
							$hasOffsetValue,
							$argType->getOffsetValueType($keyType),
						];
					}
				}
			} elseif ($canRebuildAsUnsealedCat) {
				$nonConstantArrayWasUnpacked = true;
				$iterableValue = $argType->getIterableValueType();
				$unsealedKeyTypes[] = $argType->getIterableKeyType();
				$unsealedValueTypes[] = $iterableValue;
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
		foreach ($argTypes as $key => $argType) {
			$keyType = $argType->getIterableKeyType();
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
				TypeCombinator::union(...$unsealedKeyTypes),
				TypeCombinator::union(...$unsealedValueTypes),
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
	 */
	private static function getConstantArrayType(array $argTypes, array $optionalArgTypes, bool $renumbersIntegerKeys): Type
	{
		$newArrayBuilder = ConstantArrayTypeBuilder::createEmpty();
		// the result lists each key where it first comes, and appends renumbered integer keys
		$keyOrderKnown = true;
		/** @var array<int|string, int> $keyPositions */
		$keyPositions = [];
		/** @var array<int|string, true> $placedKeys keys that are surely where the result lists them */
		$placedKeys = [];
		$keyCount = 0;
		$mayBeMissingAppendedKey = false;
		$keyListedAfterMissingAppendedKey = false;
		$unsealed = null;
		foreach ($argTypes as $argIndex => $argType) {
			$isOptionalArg = in_array($argIndex, $optionalArgTypes, true);

			$constantArrays = $argType->getConstantArrays();
			if ($renumbersIntegerKeys) {
				$renumberedArrays = array_map(static fn (ConstantArrayType $array): ConstantArrayType => $array->inRenumberingOrder(), $constantArrays);
				if ($renumberedArrays !== $constantArrays) {
					// the integer keys are renumbered in the order the array has them
					$argType = TypeCombinator::union(...$renumberedArrays);
					$constantArrays = $renumberedArrays;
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

			if (!self::listKeysInOrder($constantArrays, $keyTypes)) {
				$keyOrderKnown = false;
			}

			foreach ($keyTypes as $keyType) {
				$isAppended = $renumbersIntegerKeys && $keyType instanceof ConstantIntegerType;
				$isOptional = $isOptionalArg || !$argType->hasOffsetValueType($keyType)->yes();
				if ($isAppended) {
					if ($keyListedAfterMissingAppendedKey) {
						// without the missing value, this value gets its integer key and comes before the keys listed after it
						$keyOrderKnown = false;
					}
					if ($isOptional) {
						$mayBeMissingAppendedKey = true;
					}
					$keyCount++;
				} else {
					$key = $keyType->getValue();
					if (!isset($keyPositions[$key])) {
						$keyPositions[$key] = $keyCount++;
						if ($mayBeMissingAppendedKey) {
							$keyListedAfterMissingAppendedKey = true;
						}
					} elseif (!isset($placedKeys[$key]) && $keyPositions[$key] !== $keyCount - 1) {
						// the key can be missing where the result lists it, and then comes here, after keys the result lists after it
						$keyOrderKnown = false;
					}
					if (!$isOptional) {
						$placedKeys[$key] = true;
					}
				}

				$newArrayBuilder->setOffsetValueType(
					// a null offset appends the value with the next integer key
					$isAppended ? null : $keyType,
					$argType->getOffsetValueType($keyType),
					$isOptional,
				);
			}
		}

		if ($keyOrderKnown) {
			$newArrayBuilder->makeKeyOrderKnown();
		}

		if ($unsealed !== null) {
			// Union all input unsealed slots — extras can come from
			// any of the input arrays at otherwise-unmentioned keys.
			$newArrayBuilder->makeUnsealed($unsealed[0], $unsealed[1]);
		}

		return $newArrayBuilder->getArray();
	}

	/**
	 * Whether every array knows the order of its keys, and lists them in the order of $keyTypes.
	 *
	 * @param list<ConstantArrayType> $constantArrays
	 * @param array<int|string, ConstantIntegerType|ConstantStringType> $keyTypes
	 */
	private static function listKeysInOrder(array $constantArrays, array $keyTypes): bool
	{
		$positions = [];
		foreach (array_keys($keyTypes) as $position => $key) {
			$positions[$key] = $position;
		}
		foreach ($constantArrays as $constantArray) {
			if (!$constantArray->isKeyOrderKnown()) {
				return false;
			}
			$previousPosition = -1;
			foreach ($constantArray->getKeyTypes() as $keyType) {
				$position = $positions[$keyType->getValue()];
				if ($position < $previousPosition) {
					return false;
				}
				$previousPosition = $position;
			}
		}

		return true;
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
