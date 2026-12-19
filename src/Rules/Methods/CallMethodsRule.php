<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\NullsafeOperatorHelper;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Internal\SprintfHelper;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Rules\FunctionCallParametersCheck;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\NonStringableDynamicAccessCheck;
use PHPStan\Rules\Rule;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\UnionType;
use function array_column;
use function array_merge;
use function array_values;
use function count;

/**
 * @implements Rule<Node\Expr\MethodCall>
 */
#[RegisteredRule(level: 0)]
final class CallMethodsRule implements Rule
{

	public function __construct(
		private MethodCallCheck $methodCallCheck,
		private FunctionCallParametersCheck $parametersCheck,
		private NonStringableDynamicAccessCheck $nonStringableDynamicAccessCheck,
		#[AutowiredParameter(ref: '%featureToggles.checkUnionReceiverMembers%')]
		private bool $checkUnionReceiverMembers,
	)
	{
	}

	public function getNodeType(): string
	{
		return MethodCall::class;
	}

	public function processNode(Node $node, Scope&NodeCallbackInvoker&CollectedDataEmitter $scope): array
	{
		$errors = [];
		if ($node->name instanceof Node\Identifier) {
			$methodNameScopes = [$node->name->name => $scope];
		} else {
			$nameType = $scope->getType($node->name);
			$methodNameScopes = [];
			foreach ($nameType->getConstantStrings() as $constantString) {
				$name = $constantString->getValue();
				$methodNameScopes[$name] = $scope->filterByTruthyValue(new Identical($node->name, new String_($name)));
			}

			$errors = array_merge($errors, $this->nonStringableDynamicAccessCheck->checkStringName(
				$scope,
				$node->name,
				'Method name for %s must be a string, but %s was given.',
				$node->var,
				'method.nameNotString',
			));
		}

		foreach ($methodNameScopes as $methodName => $methodScope) {
			$errors = array_merge($errors, $this->processSingleMethodCall(
				$methodScope,
				$node,
				(string) $methodName, // @phpstan-ignore cast.useless
			));
		}

		return $errors;
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	private function processSingleMethodCall(Scope&NodeCallbackInvoker&CollectedDataEmitter $scope, MethodCall $node, string $methodName): array
	{
		[$errors, $methodReflection] = $this->methodCallCheck->check($scope, $methodName, $node->var, $node->name);
		if ($methodReflection === null) {
			return $errors;
		}

		// a method of a union of objects is checked once per member, with the scope narrowed
		// to it: arguments that vary together with the object, like $c->remove($c->getFirst())
		// or ones assigned in the same branches, are then read as what they are for that member.
		// The null a nullsafe operator earlier in the chain adds is no member: the call does not
		// happen then, and narrowing away a member of a long chain costs as much as walking it
		$receiverType = $this->checkUnionReceiverMembers ? $scope->getType(NullsafeOperatorHelper::getNullsafeShortcircuitedExprRespectingScope($scope, $node->var)) : null;
		if ($receiverType instanceof UnionType && !$receiverType instanceof BenevolentUnionType && !$receiverType instanceof TemplateType) {
			$memberMethods = [];
			foreach ($receiverType->getTypes() as $memberType) {
				$memberMethodReflection = $scope->getMethodReflection($memberType, $methodName);
				if ($memberMethodReflection === null) {
					continue;
				}

				$memberMethods[] = [$memberType, $memberMethodReflection];
			}

			if ($memberMethods !== []) {
				if (count($memberMethods) === count($receiverType->getTypes()) && UnionMemberMethods::haveSameSignature(array_column($memberMethods, 1))) {
					return array_merge($errors, $this->checkParameters($scope, $node, $memberMethods[0][1], true, []));
				}

				$memberErrors = [];
				$checkedDeclaringClasses = [];
				// the union's variants combine those of every member, so they are combined once, not once per member
				$wholeCalleeVariants = $methodReflection->getVariants();
				foreach ($memberMethods as [$memberType, $memberMethodReflection]) {
					$memberScope = $scope->filterByTruthyValue(new Identical($node->var, new TypeExpr($memberType)));
					$declaringClassName = $memberMethodReflection->getDeclaringClass()->getName();
					foreach ($this->checkParameters($memberScope, $node, $memberMethodReflection, !isset($checkedDeclaringClasses[$declaringClassName]), $wholeCalleeVariants) as $error) {
						$memberErrors[$error->getMessage()] = $error;
					}
					$checkedDeclaringClasses[$declaringClassName] = true;
				}

				return array_merge($errors, array_values($memberErrors));
			}
		}

		return array_merge($errors, $this->checkParameters($scope, $node, $methodReflection, true, []));
	}

	/**
	 * @param list<ParametersAcceptor> $wholeCalleeVariants
	 * @return list<IdentifierRuleError>
	 */
	private function checkParameters(Scope&NodeCallbackInvoker&CollectedDataEmitter $scope, MethodCall $node, ExtendedMethodReflection $methodReflection, bool $collectRenamedNamedArguments, array $wholeCalleeVariants): array
	{
		$declaringClass = $methodReflection->getDeclaringClass();
		$messagesMethodName = SprintfHelper::escapeFormatString($declaringClass->getDisplayName() . '::' . $methodReflection->getName() . '()');

		return $this->parametersCheck->check(
			ParametersAcceptorSelector::selectFromArgs(
				$scope,
				$node->getArgs(),
				$methodReflection->getVariants(),
				$methodReflection->getNamedArgumentsVariants(),
			),
			$scope,
			$declaringClass->isBuiltin(),
			$node,
			'method',
			$methodReflection->acceptsNamedArguments(),
			'Method ' . $messagesMethodName . ' invoked with %d parameter, %d required.',
			'Method ' . $messagesMethodName . ' invoked with %d parameters, %d required.',
			'Method ' . $messagesMethodName . ' invoked with %d parameter, at least %d required.',
			'Method ' . $messagesMethodName . ' invoked with %d parameters, at least %d required.',
			'Method ' . $messagesMethodName . ' invoked with %d parameter, %d-%d required.',
			'Method ' . $messagesMethodName . ' invoked with %d parameters, %d-%d required.',
			'%s of method ' . $messagesMethodName . ' expects %s, %s given.',
			'Result of method ' . $messagesMethodName . ' (void) is used.',
			'%s of method ' . $messagesMethodName . ' is passed by reference, so it expects variables only.',
			'Unable to resolve the template type %s in call to method ' . $messagesMethodName,
			'Missing parameter $%s in call to method ' . $messagesMethodName . '.',
			'Unknown parameter $%s in call to method ' . $messagesMethodName . '.',
			'Return type of call to method ' . $messagesMethodName . ' contains unresolvable type.',
			'%s of method ' . $messagesMethodName . ' contains unresolvable type.',
			'Method ' . $messagesMethodName . ' invoked with %s, but it\'s not allowed because of @no-named-arguments.',
			'Constant %s is not allowed for %s of method ' . $messagesMethodName . '.',
			'Constants %s cannot be combined for %s of method ' . $messagesMethodName . '.',
			'Combining constants with | is not allowed for %s of method ' . $messagesMethodName . '.',
			$collectRenamedNamedArguments && !$methodReflection->isPrivate() && !$declaringClass->isFinal() ? [
				$declaringClass->getName(),
				$methodReflection->getName(),
			] : null,
			$methodReflection,
			[],
			$wholeCalleeVariants,
		);
	}

}
