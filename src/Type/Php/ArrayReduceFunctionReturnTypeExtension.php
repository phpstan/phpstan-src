<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\ArrayType;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

#[AutowiredService]
final class ArrayReduceFunctionReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return $functionReflection->getName() === 'array_reduce';
	}

	public function getTypeFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, Scope $scope): ?Type
	{
		$args = $functionCall->getArgs();
		if (!isset($args[1])) {
			return null;
		}

		$callbackType = $scope->getType($args[1]->value);
		if ($callbackType->isCallable()->no()) {
			return null;
		}

		$callbackReturnType = ParametersAcceptorSelector::selectFromArgs(
			$scope,
			$args,
			$callbackType->getCallableParametersAcceptors($scope),
		)->getReturnType();

		if (isset($args[2])) {
			$initialType = $scope->getType($args[2]->value);
		} else {
			$initialType = new NullType();
		}

		// only the array part of the argument reaches the callback, anything else throws a TypeError
		$iterableAtLeastOnce = TypeCombinator::intersect($scope->getType($args[0]->value), new ArrayType(new MixedType(), new MixedType()))->isIterableAtLeastOnce();
		if ($iterableAtLeastOnce->no()) {
			return $initialType;
		}
		if ($iterableAtLeastOnce->yes()) {
			return $callbackReturnType;
		}

		return TypeCombinator::union($callbackReturnType, $initialType);
	}

}
