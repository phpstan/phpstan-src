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
use ReflectionProperty;
use function count;

#[AutowiredService]
final class ReflectionPropertyConstructorThrowTypeExtension implements DynamicStaticMethodThrowTypeExtension
{

	public function __construct(private ReflectionProvider $reflectionProvider)
	{
	}

	public function isStaticMethodSupported(MethodReflection $methodReflection): bool
	{
		return $methodReflection->getName() === '__construct' && $methodReflection->getDeclaringClass()->getName() === ReflectionProperty::class;
	}

	public function getThrowTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
	{
		$args = $methodCall->getArgs();
		if (count($args) < 2) {
			return $methodReflection->getThrowType();
		}

		$propertyType = $scope->getType($args[1]->value);
		$reflectionProvider = $this->reflectionProvider;
		$accepted = ConstantStringArgumentHelper::acceptsEveryConstantString($scope->getType($args[0]->value), static function (ConstantStringType $constantString) use ($reflectionProvider, $propertyType): bool {
			if (!$reflectionProvider->hasClass($constantString->getValue())) {
				return false;
			}

			$classReflection = $reflectionProvider->getClass($constantString->getValue());
			foreach ($propertyType->getConstantStrings() as $constantPropertyString) {
				if (!$classReflection->hasInstanceProperty($constantPropertyString->getValue())) {
					return false;
				}
			}

			return true;
		});
		// the property name must be a constant string too
		if (!$accepted || !ConstantStringArgumentHelper::acceptsEveryConstantString($propertyType, static fn (): bool => true)) {
			return $methodReflection->getThrowType();
		}

		return null;
	}

}
