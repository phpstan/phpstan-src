<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\ErrorType;
use PHPStan\Type\FloatType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use function count;
use function in_array;

#[AutowiredService]
final class StrvalFamilyFunctionReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	private const FUNCTIONS = [
		'strval',
		'intval',
		'boolval',
		'floatval',
		'doubleval',
	];

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return in_array($functionReflection->getName(), self::FUNCTIONS, true);
	}

	public function getTypeFromFunctionCall(
		FunctionReflection $functionReflection,
		FuncCall $functionCall,
		Scope $scope,
	): Type
	{
		$args = $functionCall->getArgs();
		if (count($args) === 0) {
			return new NullType();
		}

		$argType = $scope->getType($args[0]->value);

		switch ($functionReflection->getName()) {
			case 'strval':
				return $argType->toString();
			case 'intval':
				if (isset($args[1]) && !$argType->isString()->no()) {
					$baseType = $scope->getType($args[1]->value);
					if (!$baseType instanceof ConstantIntegerType || $baseType->getValue() !== 10) {
						return new IntegerType();
					}
				}

				$type = $argType->toInteger();
				return $type instanceof ErrorType ? new IntegerType() : $type;
			case 'boolval':
				return $argType->toBoolean();
			case 'floatval':
			case 'doubleval':
				$type = $argType->toFloat();
				return $type instanceof ErrorType ? new FloatType() : $type;
			default:
				throw new ShouldNotHappenException();
		}
	}

}
