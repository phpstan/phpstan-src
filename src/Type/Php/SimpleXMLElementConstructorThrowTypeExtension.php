<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicStaticMethodThrowTypeExtension;
use PHPStan\Type\Type;
use SimpleXMLElement;
use Throwable;
use function count;
use function extension_loaded;
use function libxml_use_internal_errors;

#[AutowiredService]
final class SimpleXMLElementConstructorThrowTypeExtension implements DynamicStaticMethodThrowTypeExtension
{

	public function isStaticMethodSupported(MethodReflection $methodReflection): bool
	{
		return extension_loaded('simplexml')
			&& $methodReflection->getName() === '__construct'
			&& $methodReflection->getDeclaringClass()->getName() === SimpleXMLElement::class;
	}

	public function getThrowTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
	{
		$args = $methodCall->getArgs();
		if (count($args) === 0) {
			return $methodReflection->getThrowType();
		}

		$internalErrorsOld = libxml_use_internal_errors(true);

		try {
			$accepted = ConstantStringArgumentHelper::acceptsEveryConstantString($scope->getType($args[0]->value), static function (ConstantStringType $constantString): bool {
				try {
					new SimpleXMLElement($constantString->getValue());
				} catch (Throwable) {
					return false;
				}

				return true;
			});
		} finally {
			libxml_use_internal_errors($internalErrorsOld);
		}

		return $accepted ? null : $methodReflection->getThrowType();
	}

}
