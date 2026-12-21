<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use SimpleXMLElement;
use function extension_loaded;

#[AutowiredService]
final class SimpleXMLElementXpathMethodReturnTypeExtension implements DynamicMethodReturnTypeExtension
{

	public function getClass(): string
	{
		return SimpleXMLElement::class;
	}

	public function isMethodSupported(MethodReflection $methodReflection): bool
	{
		return extension_loaded('simplexml') && $methodReflection->getName() === 'xpath';
	}

	public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
	{
		$args = $methodCall->getArgs();
		if (!isset($args[0])) {
			return null;
		}

		$xmlElement = new SimpleXMLElement('<foo />');
		// a false result is not sure, since it's maybe a namespaced xpath
		$accepted = ConstantStringArgumentHelper::acceptsEveryConstantString($scope->getType($args[0]->value), static fn (ConstantStringType $constantString): bool => @$xmlElement->xpath($constantString->getValue()) !== false);
		if (!$accepted) {
			return null;
		}

		$variant = ParametersAcceptorSelector::selectFromArgs($scope, $args, $methodReflection->getVariants());

		return TypeCombinator::remove($variant->getReturnType(), new ConstantBooleanType(false));
	}

}
