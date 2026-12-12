<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicStaticMethodThrowTypeExtension;
use PHPStan\Type\Type;
use ReflectionClassConstant;
use function count;

#[AutowiredService]
final class ReflectionClassConstantConstructorThrowTypeExtension implements DynamicStaticMethodThrowTypeExtension
{

	public function __construct(private ReflectionProvider $reflectionProvider)
	{
	}

	public function isStaticMethodSupported(MethodReflection $methodReflection): bool
	{
		return $methodReflection->getName() === '__construct' && $methodReflection->getDeclaringClass()->getName() === ReflectionClassConstant::class;
	}

	public function getThrowTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
	{
		$args = $methodCall->getArgs();
		if (count($args) < 2) {
			return $methodReflection->getThrowType();
		}

		$constantType = $scope->getType($args[1]->value);
		$reflectionProvider = $this->reflectionProvider;
		$accepted = ConstantStringArgumentHelper::acceptsEveryConstantString($scope->getType($args[0]->value), static function (ConstantStringType $constantString) use ($reflectionProvider, $constantType): bool {
			if (!$reflectionProvider->hasClass($constantString->getValue())) {
				return false;
			}

			$classReflection = $reflectionProvider->getClass($constantString->getValue());
			foreach ($constantType->getConstantStrings() as $constantConstantString) {
				if (!$classReflection->hasConstant($constantConstantString->getValue())) {
					return false;
				}
			}

			return true;
		});
		// the constant name must be a constant string too
		if (!$accepted || !ConstantStringArgumentHelper::acceptsEveryConstantString($constantType, static fn (): bool => true)) {
			return $methodReflection->getThrowType();
		}

		return null;
	}

}
