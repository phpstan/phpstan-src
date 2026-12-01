<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\Expr\MethodCall;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\MethodTypeSpecifyingExtension;
use function uniqid;

/**
 * Like phpstan-doctrine's QueryBuilderTypeSpecifyingExtension, every call
 * re-specifies the receiver with a type of a new identity, so a loop calling
 * it never converges although it does not assign the receiver.
 */
final class Bug15915TypeSpecifyingExtension implements MethodTypeSpecifyingExtension, TypeSpecifierAwareExtension
{

	private TypeSpecifier $typeSpecifier;

	public function setTypeSpecifier(TypeSpecifier $typeSpecifier): void
	{
		$this->typeSpecifier = $typeSpecifier;
	}

	public function getClass(): string
	{
		return 'Bug15872\Builder';
	}

	public function isMethodSupported(MethodReflection $methodReflection, MethodCall $node, TypeSpecifierContext $context): bool
	{
		return $methodReflection->getName() === 'setParameter' && $context->null();
	}

	public function specifyTypes(MethodReflection $methodReflection, MethodCall $node, Scope $scope, TypeSpecifierContext $context): SpecifiedTypes
	{
		return $this->typeSpecifier->create($node->var, new Bug15872TrackedBuilderType(uniqid()), TypeSpecifierContext::createTruthy(), $scope)->setAlwaysOverwriteTypes();
	}

}
