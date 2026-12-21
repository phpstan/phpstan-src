<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use DateInterval;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicStaticMethodThrowTypeExtension;
use PHPStan\Type\Type;
use Throwable;
use function count;

#[AutowiredService]
final class DateIntervalCreateFromDateStringThrowTypeExtension implements DynamicStaticMethodThrowTypeExtension
{

	public function isStaticMethodSupported(MethodReflection $methodReflection): bool
	{
		return $methodReflection->getName() === 'createFromDateString'
			&& $methodReflection->getDeclaringClass()->getName() === DateInterval::class;
	}

	public function getThrowTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
	{
		$args = $methodCall->getArgs();
		if (count($args) === 0) {
			return null;
		}

		if ($scope->getPhpVersion()->hasDateTimeExceptions()->no()) {
			return null;
		}

		$accepted = ConstantStringArgumentHelper::acceptsEveryConstantString($scope->getType($args[0]->value), static function (ConstantStringType $constantString): bool {
			// createFromDateString() only throws since PHP 8.3, before that it warns and returns false.
			// The analysed version can be 8.3+ while this process runs on an older one,
			// so detect the failure through the return value instead of the exception.
			try {
				$result = @DateInterval::createFromDateString($constantString->getValue());
			} catch (Throwable) {
				$result = false;
			}

			return $result !== false;
		});

		return $accepted ? null : $methodReflection->getThrowType();
	}

}
