<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function count;

#[AutowiredService]
final class ArrayChunkFunctionReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return $functionReflection->getName() === 'array_chunk';
	}

	public function getTypeFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, Scope $scope): ?Type
	{
		$args = $functionCall->getArgs();
		if (count($args) < 2) {
			return null;
		}

		$arrayType = $scope->getType($args[0]->value);
		if ($arrayType->isArray()->no()) {
			if ($scope->getPhpVersion()->arrayFunctionsReturnNullWithNonArray()->no()) {
				return new NeverType();
			}

			return new NullType();
		}

		$lengthType = $scope->getType($args[1]->value);
		$negativeOrZero = IntegerRangeType::fromInterval(null, 0);
		if ($negativeOrZero->isSuperTypeOf($lengthType)->yes()) {
			if ($scope->getPhpVersion()->throwsValueErrorForInternalFunctions()->yes()) {
				return new NeverType();
			}

			return new NullType();
		}

		$preserveKeysType = isset($args[2]) ? $scope->getType($args[2]->value) : new ConstantBooleanType(false);

		$preserveKeys = $preserveKeysType->toBoolean()->isTrue();
		if ($preserveKeys->maybe()) {
			return TypeCombinator::union(
				$arrayType->chunkArray($lengthType, TrinaryLogic::createYes()),
				$arrayType->chunkArray($lengthType, TrinaryLogic::createNo()),
			);
		}

		return $arrayType->chunkArray($lengthType, $preserveKeys);
	}

}
