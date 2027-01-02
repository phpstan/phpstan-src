<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\Accessory\AccessoryLowercaseStringType;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function strtolower;

#[AutowiredService]
final class Md5Sha1ReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	private const SUPPORTED_FUNCTIONS = [
		'md5' => false,
		'md5_file' => true,
		'sha1' => false,
		'sha1_file' => true,
	];

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return isset(self::SUPPORTED_FUNCTIONS[strtolower($functionReflection->getName())]);
	}

	public function getTypeFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, Scope $scope): ?Type
	{
		$args = $functionCall->getArgs();
		if (!isset($args[0])) {
			return null;
		}

		$functionName = strtolower($functionReflection->getName());
		if (!isset(self::SUPPORTED_FUNCTIONS[$functionName])) {
			throw new ShouldNotHappenException();
		}
		$binaryType = HashFunctionArgumentTypeResolver::resolve(
			$args,
			$scope,
			1,
			'binary',
			new ConstantBooleanType(false),
		)
			?? new BooleanType();

		$stringTypes = [
			new StringType(),
			new AccessoryNonFalsyStringType(),
		];
		if ($binaryType->toBoolean()->isFalse()->yes()) {
			$stringTypes[] = new AccessoryLowercaseStringType();
		}

		$returnType = new IntersectionType($stringTypes);
		if (self::SUPPORTED_FUNCTIONS[$functionName]) {
			$returnType = TypeCombinator::union($returnType, new ConstantBooleanType(false));
		}

		return $returnType;
	}

}
