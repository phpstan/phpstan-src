<?php declare(strict_types = 1);

namespace PHPStan\Rules\Classes;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\Php\PhpMethodFromParserNodeReflection;
use PHPStan\Rules\MultipleNodeTypesRule;
use PHPStan\Rules\RuleErrorBuilder;
use function in_array;
use function sprintf;
use function strtolower;

/**
 * @implements MultipleNodeTypesRule<Node\Expr>
 */
#[Conditional(
	attribute: new RegisteredRule(level: 0),
	if: '%featureToggles.newStaticInAbstractClassStaticMethod%',
)]
final class NewStaticInAbstractClassStaticMethodRule implements MultipleNodeTypesRule
{

	public function getNodeTypes(): array
	{
		return [
			Node\Expr\New_::class,
			Node\Expr\StaticCall::class,
			StaticMethodCallableNode::class,
		];
	}

	public function getNodeType(): string
	{
		return Node\Expr::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if ($node instanceof StaticMethodCallableNode) {
			$node = $node->getOriginalNode();
		}

		if (!$node instanceof Node\Expr\New_ && !$node instanceof Node\Expr\StaticCall) {
			return [];
		}

		if (!$node->class instanceof Node\Name) {
			return [];
		}

		if (!$scope->isInClass()) {
			return [];
		}

		$className = strtolower($node->class->toString());
		if ($node instanceof Node\Expr\New_) {
			if ($className !== 'static') {
				return [];
			}
		} elseif (
			!in_array($className, [
				'self',
				'static',
				'parent',
			], true)
			|| !$node->name instanceof Node\Identifier
		) {
			// self::, static:: and parent:: keep the called class, so a tagged method
			// called through them instantiates the abstract class too
			return [];
		}

		$classReflection = $scope->getClassReflection();
		if (!$classReflection->isAbstract()) {
			return [];
		}

		$inMethod = $scope->getFunction();
		if (!$inMethod instanceof PhpMethodFromParserNodeReflection) {
			return [];
		}

		if (!$inMethod->isStatic()) {
			return [];
		}

		// StaticMethodCallCheck reports the calls on an abstract class instead.
		// The scope's method reflection does not carry the resolved PHPDoc.
		if ($this->isCallOnConcreteClass($classReflection->getNativeMethod($inMethod->getName()))) {
			return [];
		}

		if ($node instanceof Node\Expr\New_) {
			return [
				RuleErrorBuilder::message(sprintf(
					'Unsafe usage of new static() in abstract class %s in static method %s().',
					$classReflection->getDisplayName(),
					$inMethod->getName(),
				))
					->identifier('new.staticInAbstractClassStaticMethod')
					->tip(sprintf(
						'Direct call to %s::%s() would crash because an abstract class cannot be instantiated. If the method is only called on concrete subclasses, tag it with @phpstan-call-on-concrete-class.',
						$classReflection->getName(),
						$inMethod->getName(),
					))
					->build(),
			];
		}

		$calledClassReflection = $className === 'parent' ? $classReflection->getParentClass() : $classReflection;
		$calledMethodName = $node->name->toString();
		if ($calledClassReflection === null || !$calledClassReflection->hasMethod($calledMethodName)) {
			return [];
		}

		$calledMethod = $calledClassReflection->getMethod($calledMethodName, $scope);
		if (!$calledMethod->isStatic() || !$this->isCallOnConcreteClass($calledMethod)) {
			return [];
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'Unsafe call to static method %s::%s() in abstract class %s in static method %s().',
				$calledMethod->getDeclaringClass()->getDisplayName(),
				$calledMethod->getName(),
				$classReflection->getDisplayName(),
				$inMethod->getName(),
			))
				->identifier('new.staticInAbstractClassStaticMethod')
				->tip(sprintf(
					'Direct call to %s::%s() would crash because %s::%s() is tagged @phpstan-call-on-concrete-class. If %s() is only called on concrete subclasses, tag it too.',
					$classReflection->getName(),
					$inMethod->getName(),
					$calledMethod->getDeclaringClass()->getName(),
					$calledMethod->getName(),
					$inMethod->getName(),
				))
				->build(),
		];
	}

	private function isCallOnConcreteClass(ExtendedMethodReflection $method): bool
	{
		$resolvedPhpDoc = $method->getResolvedPhpDoc();

		return $resolvedPhpDoc !== null && $resolvedPhpDoc->isCallOnConcreteClass();
	}

}
