<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Type\ArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;
use function count;

#[AutowiredService]
final class CountCharsFunctionDynamicReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return $functionReflection->getName() === 'count_chars';
	}

	public function getTypeFromFunctionCall(
		FunctionReflection $functionReflection,
		FuncCall $functionCall,
		Scope $scope,
	): ?Type
	{
		$args = $functionCall->getArgs();

		if (count($args) < 1) {
			return null;
		}

		$modeType = count($args) === 2 ? $scope->getType($args[1]->value) : new ConstantIntegerType(0);
		$throwsValueError = $scope->getPhpVersion()->throwsValueErrorForInternalFunctions();

		$arrayType = new ArrayType(new IntegerType(), new IntegerType());
		$stringType = new StringType();
		$arrayMode = IntegerRangeType::fromInterval(0, 2)->isSuperTypeOf($modeType);

		if ($arrayMode->yes()) {
			return $throwsValueError->yes()
				? $arrayType
				: TypeUtils::toBenevolentUnion(new UnionType([$arrayType, new ConstantBooleanType(false)]));
		}

		if ($arrayMode->maybe()) {
			return $throwsValueError->yes()
				? new UnionType([$arrayType, $stringType])
				: TypeUtils::toBenevolentUnion(new UnionType([$arrayType, $stringType, new ConstantBooleanType(false)]));
		}

		return $throwsValueError->yes()
			? $stringType
			: TypeUtils::toBenevolentUnion(new UnionType([$stringType, new ConstantBooleanType(false)]));
	}

}
