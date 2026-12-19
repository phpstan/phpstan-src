<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\ErrorType;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function strtolower;

#[AutowiredService]
final class IteratorToArrayFunctionReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return strtolower($functionReflection->getName()) === 'iterator_to_array';
	}

	public function getTypeFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, Scope $scope): ?Type
	{
		$arguments = $functionCall->getArgs();

		if ($arguments === []) {
			return null;
		}

		$traversableType = $scope->getType($arguments[0]->value);

		$preserveKeys = isset($arguments[1])
			? $scope->getType($arguments[1]->value)->toBoolean()->isTrue()
			: TrinaryLogic::createYes();

		$results = [];
		if (!$preserveKeys->yes()) {
			$results[] = new IntersectionType([new ArrayType(
				IntegerRangeType::createAllGreaterThanOrEqualTo(0),
				$traversableType->getIterableValueType(),
			), new AccessoryArrayListType()]);
		}

		if (!$preserveKeys->no()) {
			$arrayKeyType = $traversableType->getIterableKeyType()->toArrayKey();
			$results[] = $arrayKeyType instanceof ErrorType
				? new NeverType(true)
				: new ArrayType(
					$arrayKeyType,
					$traversableType->getIterableValueType(),
				);
		}

		return TypeCombinator::union(...$results);
	}

}
