<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use DateInterval;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicStaticMethodThrowTypeExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use Throwable;
use function count;

#[AutowiredService]
final class DateIntervalConstructorThrowTypeExtension implements DynamicStaticMethodThrowTypeExtension
{

	public function isStaticMethodSupported(MethodReflection $methodReflection): bool
	{
		return $methodReflection->getName() === '__construct' && $methodReflection->getDeclaringClass()->getName() === DateInterval::class;
	}

	public function getThrowTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
	{
		$args = $methodCall->getArgs();
		if (count($args) === 0) {
			return $methodReflection->getThrowType();
		}

		$accepted = ConstantStringArgumentHelper::acceptsEveryConstantString($scope->getType($args[0]->value), static function (ConstantStringType $constantString): bool {
			try {
				new DateInterval($constantString->getValue());
			} catch (Throwable) {
				return false;
			}

			return true;
		});

		return $accepted ? null : $this->exceptionType($scope);
	}

	private function exceptionType(Scope $scope): Type
	{
		if ($scope->getPhpVersion()->hasDateTimeExceptions()->yes()) {
			return new ObjectType('DateMalformedIntervalStringException');
		}

		return new ObjectType('Exception');
	}

}
