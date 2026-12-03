<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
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
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\Generic\ArrayKeyTemplateHelper;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use function count;
use function in_array;
use function is_string;
use function strtolower;

#[AutowiredService]
final class ArrayReplaceFunctionReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return strtolower($functionReflection->getName()) === 'array_replace';
	}

	public function getTypeFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, Scope $scope): ?Type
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
			$newArrayBuilder = ConstantArrayTypeBuilder::createEmpty();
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
			$unsealed = null;

			foreach ($argTypes as $argIndex => $argType) {
				$isOptionalArg = in_array($argIndex, $optionalArgTypes, true);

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

					$unsealed = $unsealed === null ? $unsealedTypes : ArrayKeyTemplateHelper::unionEntryTypes($unsealed, $unsealedTypes);
				}

				foreach ($keyTypes as $keyType) {
					$newArrayBuilder->setOffsetValueType(
						$keyType,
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

		$offsetTypes = [];
		$nonConstantArrayWasUnpacked = false;
		$unsealedKeyTypes = [];
		$unsealedValueTypes = [];
		// Only switch to the unsealed-CAT result format when every CAT
		// input has explicit sealedness — see the matching gate in
		// `ArrayMergeFunctionDynamicReturnTypeExtension` for the
		// rationale.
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

			if (!$argType->isList()->yes()) {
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

		if ($nonConstantArrayWasUnpacked) {
			$builder = ConstantArrayTypeBuilder::createEmpty();
			foreach ($offsetTypes as $key => [$hasOffsetValue, $offsetType]) {
				if ($hasOffsetValue->no()) {
					continue;
				}
				$constKey = is_string($key) ? new ConstantStringType($key) : new ConstantIntegerType($key);
				$builder->setOffsetValueType($constKey, $offsetType, !$hasOffsetValue->yes());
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
				$keyType = is_string($key) ? new ConstantStringType($key) : new ConstantIntegerType($key);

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

}
