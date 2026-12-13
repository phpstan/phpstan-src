<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use DateTime;
use DateTimeImmutable;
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
use function in_array;

#[AutowiredService]
final class DateTimeConstructorThrowTypeExtension implements DynamicStaticMethodThrowTypeExtension
{

	public function isStaticMethodSupported(MethodReflection $methodReflection): bool
	{
		return $methodReflection->getName() === '__construct' && in_array($methodReflection->getDeclaringClass()->getName(), [DateTime::class, DateTimeImmutable::class], true);
	}

	public function getThrowTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
	{
		$args = $methodCall->getArgs();
		if (count($args) === 0) {
			return null;
		}

		$accepted = ConstantStringArgumentHelper::acceptsEveryConstantString($scope->getType($args[0]->value), static function (ConstantStringType $constantString): bool {
			try {
				new DateTime($constantString->getValue());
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
			return new ObjectType('DateMalformedStringException');
		}

		return new ObjectType('Exception');
	}

}
