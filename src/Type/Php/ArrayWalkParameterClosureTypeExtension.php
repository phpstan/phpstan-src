<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\Native\NativeParameterReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\PassedByReference;
use PHPStan\Type\ClosureType;
use PHPStan\Type\FunctionParameterClosureTypeExtension;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use function in_array;

#[AutowiredService]
final class ArrayWalkParameterClosureTypeExtension implements FunctionParameterClosureTypeExtension
{

	public function isFunctionSupported(FunctionReflection $functionReflection, ParameterReflection $parameter): bool
	{
		return in_array($functionReflection->getName(), ['array_walk', 'array_walk_recursive'], true) && $parameter->getName() === 'callback';
	}

	public function getTypeFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, ParameterReflection $parameter, Scope $scope): ?Type
	{
		$args = ArgumentsNormalizer::reorderArgs($functionReflection->getNamedArgumentsVariants()[0] ?? $functionReflection->getVariants()[0], $functionCall->getArgs()) ?? [];
		if (!isset($args[0])) {
			return null;
		}

		$arrayType = $scope->getType($args[0]->value);
		if ($functionReflection->getName() === 'array_walk_recursive' && $arrayType->isArray()->yes()) {
			// the callback is called with the values that are not arrays, at any depth
			[$keyType, $valueType] = NestedArrayLeaves::get($arrayType);
		} else {
			$keyType = $scope->getIterableKeyType($arrayType);
			$valueType = $scope->getIterableValueType($arrayType);
		}
		$parameters = [
			new NativeParameterReflection('item', false, $valueType, PassedByReference::createReadsArgument(), false, null),
			new NativeParameterReflection('key', false, $keyType, PassedByReference::createNo(), false, null),
		];
		if (isset($args[2])) {
			$parameters[] = new NativeParameterReflection('arg', false, $scope->getType($args[2]->value), PassedByReference::createNo(), false, null);
		}

		return new ClosureType($parameters, new MixedType());
	}

}
