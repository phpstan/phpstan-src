<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PhpParser\Node;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredExtensions;
use PHPStan\DependencyInjection\ExtensionsCollection;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\ClassMethodsNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Methods\AlwaysUsedMethodExtension;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ObjectType;
use function array_diff_key;
use function array_map;
use function count;
use function sprintf;
use function strtolower;

/**
 * @implements Rule<ClassMethodsNode>
 */
#[RegisteredRule(level: 4)]
final class UnusedPrivateMethodRule implements Rule
{

	/**
	 * @param ExtensionsCollection<AlwaysUsedMethodExtension> $extensions
	 */
	public function __construct(
		#[AutowiredExtensions(of: AlwaysUsedMethodExtension::class)]
		private ExtensionsCollection $extensions,
		private PrivateMemberInTraitHelper $privateMemberInTraitHelper,
	)
	{
	}

	public function getNodeType(): string
	{
		return ClassMethodsNode::class;
	}

	public function processNode(Node $node, Scope&CollectedDataEmitter $scope): array
	{
		if (!$node->getClass() instanceof Node\Stmt\Class_ && !$node->getClass() instanceof Node\Stmt\Enum_) {
			return [];
		}
		$classReflection = $node->getClassReflection();
		$classType = new ObjectType($classReflection->getName(), classReflection: $classReflection);
		$constructor = null;
		if ($classReflection->hasConstructor()) {
			$constructor = $classReflection->getConstructor();
		}

		$methods = [];
		$traitMethods = [];
		foreach ($node->getMethods() as $method) {
			if (!$method->getNode()->isPrivate()) {
				continue;
			}
			if (
				$method->isDeclaredInTrait()
				&& (
					!$this->privateMemberInTraitHelper->isClosedProject()
					// the name is an alias, see PrivateMemberInTraitHelper::emitAdaptedMethods()
					|| $method->getNode()->hasAttribute('originalTraitMethodName')
				)
			) {
				continue;
			}
			$methodName = $method->getNode()->name->toString();
			if ($constructor !== null && $constructor->getName() === $methodName) {
				continue;
			}
			if (strtolower($methodName) === '__clone') {
				continue;
			}

			if (!$method->isDeclaredInTrait() && $this->isOverridingPrivateTraitMethod($classReflection, $methodName)) {
				continue;
			}

			$methodReflection = $classReflection->getNativeMethod($methodName);
			foreach ($this->extensions->getAll() as $extension) {
				if ($extension->isAlwaysUsed($methodReflection)) {
					continue 2;
				}
			}

			$methods[strtolower($methodName)] = $method;
			if (!$method->isDeclaredInTrait()) {
				continue;
			}

			$traitMethods[strtolower($methodName)] = $method;
		}

		$arrayCalls = [];
		foreach ($node->getMethodCalls() as $methodCall) {
			$methodCallNode = $methodCall->getNode();
			if ($methodCallNode instanceof Node\Expr\Array_) {
				$arrayCalls[] = $methodCall;
				continue;
			}
			$callScope = $methodCall->getScope();
			if ($methodCallNode->name instanceof Identifier) {
				$methodNames = [$methodCallNode->name->toString()];
			} else {
				$methodNameType = $callScope->getType($methodCallNode->name);
				$strings = $methodNameType->getConstantStrings();
				if (count($strings) === 0) {
					// handle subtractions of a dynamic method call
					foreach ($methods as $lowerMethodName => $method) {
						if ((new ConstantStringType($method->getNode()->name->toString()))->isSuperTypeOf($methodNameType)->no()) {
							continue;
						}

						unset($methods[$lowerMethodName]);
					}

					continue;
				}

				$methodNames = array_map(static fn (ConstantStringType $type): string => $type->getValue(), $strings);
			}

			if ($methodCallNode instanceof Node\Expr\MethodCall) {
				$calledOnType = $callScope->getType($methodCallNode->var);
			} else {
				if ($methodCallNode->class instanceof Node\Name) {
					$calledOnType = $callScope->resolveTypeByName($methodCallNode->class);
				} else {
					$calledOnType = $callScope->getType($methodCallNode->class)->getObjectTypeOrClassStringObjectType();
				}
			}

			$inMethod = $callScope->getFunction();

			foreach ($methodNames as $methodName) {
				$methodReflection = $callScope->getMethodReflection($calledOnType, $methodName);
				if ($methodReflection === null) {
					if (!$classType->isSuperTypeOf($calledOnType)->no()) {
						unset($methods[strtolower($methodName)]);
					}
					continue;
				}
				if ($methodReflection->getDeclaringClass()->getName() !== $classReflection->getName()) {
					if (!$classType->isSuperTypeOf($calledOnType)->no()) {
						unset($methods[strtolower($methodName)]);
					}
					continue;
				}
				if ($inMethod instanceof MethodReflection && $inMethod->getName() === $methodName) {
					continue;
				}
				unset($methods[strtolower($methodName)]);
			}
		}

		if (count($methods) > 0) {
			foreach ($arrayCalls as $arrayCall) {
				/** @var Node\Expr\Array_ $array */
				$array = $arrayCall->getNode();
				$arrayScope = $arrayCall->getScope();
				$arrayType = $arrayScope->getType($array);
				if (!$arrayType->isCallable()->yes()) {
					continue;
				}
				foreach ($arrayType->getConstantArrays() as $constantArray) {
					foreach ($constantArray->findTypeAndMethodNames() as $typeAndMethod) {
						if ($typeAndMethod->isUnknown()) {
							$methods = [];
							break 3;
						}
						if (!$typeAndMethod->getCertainty()->yes()) {
							$methods = [];
							break 3;
						}

						$methodName = $typeAndMethod->getMethod();
						$inMethod = $arrayScope->getFunction();
						if ($inMethod instanceof MethodReflection && $inMethod->getName() === $methodName) {
							continue;
						}

						$calledOnType = $typeAndMethod->getType();
						$methodReflection = $arrayScope->getMethodReflection($calledOnType, $methodName);
						if ($methodReflection === null) {
							continue;
						}

						if ($methodReflection->getDeclaringClass()->getName() !== $classReflection->getName()) {
							continue;
						}

						unset($methods[strtolower($methodName)]);
					}
				}
			}
		}

		$this->privateMemberInTraitHelper->emitAdaptedMethods($scope, $classReflection, $node->getClass());
		$this->privateMemberInTraitHelper->emitUsed($scope, $classReflection, PrivateMemberInTraitHelper::KIND_METHOD, $traitMethods, $methods);

		$errors = [];
		foreach (array_diff_key($methods, $traitMethods) as $method) {
			$originalMethodName = $method->getNode()->name->toString();
			$methodType = 'Method';
			if ($method->getNode()->isStatic()) {
				$methodType = 'Static method';
			}
			$errors[] = self::createErrorBuilder(sprintf('%s %s::%s()', $methodType, $classReflection->getDisplayName(), $originalMethodName))
				->line($method->getNode()->getStartLine())
				->build();
		}

		return $errors;
	}

	/**
	 * @return RuleErrorBuilder<IdentifierRuleError>
	 */
	public static function createErrorBuilder(string $methodDescription): RuleErrorBuilder
	{
		return RuleErrorBuilder::message(sprintf('%s is unused.', $methodDescription))
			->identifier('method.unused');
	}

	/**
	 * A private method overriding a private method of a used trait is called from
	 * the trait's own methods. Those call sites are invisible when the trait is not
	 * part of the analysed files.
	 */
	private function isOverridingPrivateTraitMethod(ClassReflection $classReflection, string $methodName): bool
	{
		foreach ($classReflection->getTraits() as $trait) {
			if (!$trait->hasNativeMethod($methodName)) {
				continue;
			}

			if (!$trait->getNativeMethod($methodName)->isPrivate()) {
				continue;
			}

			return true;
		}

		return false;
	}

}
