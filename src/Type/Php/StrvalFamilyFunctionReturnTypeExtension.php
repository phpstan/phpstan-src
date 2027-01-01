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
use PHPStan\Type\TypeCombinator;
use function count;
use function in_array;
use function intval;
use function is_int;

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
				if (count($args) === 2 && $argType->isString()->yes()) {
					$typeWithBase = $this->resolveIntvalWithBase($argType, $scope->getType($args[1]->value));
					if ($typeWithBase !== null) {
						return $typeWithBase;
					}

					return new IntegerType();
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

	private function resolveIntvalWithBase(Type $stringType, Type $baseType): ?Type
	{
		$baseValues = $baseType->getConstantScalarValues();
		if (count($baseValues) !== 1 || !is_int($baseValues[0])) {
			return null;
		}

		$base = $baseValues[0];
		if ($base !== 0 && ($base < 2 || $base > 36)) {
			return null;
		}

		$constantStrings = $stringType->getConstantStrings();
		if ($constantStrings === []) {
			return null;
		}

		$types = [];
		foreach ($constantStrings as $constantString) {
			$types[] = new ConstantIntegerType(intval($constantString->getValue(), $base));
		}

		return TypeCombinator::union(...$types);
	}

}
