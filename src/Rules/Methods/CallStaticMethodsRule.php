<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\StaticCall;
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
use PHPStan\Rules\TraitScope;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\UnionType;
use function array_column;
use function array_merge;
use function array_values;
use function count;
use function sprintf;

/**
 * @implements Rule<Node\Expr\StaticCall>
 */
#[RegisteredRule(level: 0)]
final class CallStaticMethodsRule implements Rule
{

	public function __construct(
		private StaticMethodCallCheck $methodCallCheck,
		private FunctionCallParametersCheck $parametersCheck,
		private NonStringableDynamicAccessCheck $nonStringableDynamicAccessCheck,
		#[AutowiredParameter(ref: '%featureToggles.checkUnionReceiverMembers%')]
		private bool $checkUnionReceiverMembers,
	)
	{
	}

	public function getNodeType(): string
	{
		return StaticCall::class;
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
				$node->class,
				'staticMethod.nameNotString',
			));
		}

		foreach ($methodNameScopes as $methodName => $methodScope) {
			$errors = array_merge($errors, $this->processSingleMethodCall(
				$methodScope,
				$node,
				(string) $methodName, // @phpstan-ignore cast.useless
			));
		}

		if ($errors === [] || !$scope->isInTrait()) {
			return $errors;
		}

		return TraitScope::filterParentCallErrors($scope, $node->class, $errors);
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	private function processSingleMethodCall(Scope&NodeCallbackInvoker&CollectedDataEmitter $scope, StaticCall $node, string $methodName): array
	{
		[$errors, $method] = $this->methodCallCheck->check($scope, $methodName, $node->class, $node->name);
		if ($method === null) {
			return $errors;
		}

		// a method of a union of classes is checked once per member, with the scope narrowed
		// to it, without the null of a nullsafe operator earlier in the chain - see CallMethodsRule
		$classType = $this->checkUnionReceiverMembers && $node->class instanceof Expr ? $scope->getType(NullsafeOperatorHelper::getNullsafeShortcircuitedExprRespectingScope($scope, $node->class)) : null;
		if ($classType instanceof UnionType && !$classType instanceof BenevolentUnionType && !$classType instanceof TemplateType) {
			$memberMethods = [];
			foreach ($classType->getTypes() as $memberType) {
				$memberMethod = $scope->getMethodReflection($memberType->getObjectTypeOrClassStringObjectType(), $methodName);
				if ($memberMethod === null) {
					continue;
				}

				$memberMethods[] = [$memberType, $memberMethod];
			}

			if ($memberMethods !== []) {
				if (count($memberMethods) === count($classType->getTypes()) && UnionMemberMethods::haveSameSignature(array_column($memberMethods, 1))) {
					return array_merge($errors, $this->checkParameters($scope, $node, $memberMethods[0][1], []));
				}

				$memberErrors = [];
				$wholeCalleeVariants = $method->getVariants();
				foreach ($memberMethods as [$memberType, $memberMethod]) {
					$memberScope = $scope->filterByTruthyValue(new Identical($node->class, new TypeExpr($memberType)));
					foreach ($this->checkParameters($memberScope, $node, $memberMethod, $wholeCalleeVariants) as $error) {
						$memberErrors[$error->getMessage()] = $error;
					}
				}

				return array_merge($errors, array_values($memberErrors));
			}
		}

		return array_merge($errors, $this->checkParameters($scope, $node, $method, []));
	}

	/**
	 * @param list<ParametersAcceptor> $wholeCalleeVariants
	 * @return list<IdentifierRuleError>
	 */
	private function checkParameters(Scope&NodeCallbackInvoker&CollectedDataEmitter $scope, StaticCall $node, ExtendedMethodReflection $method, array $wholeCalleeVariants): array
	{
		$displayMethodName = SprintfHelper::escapeFormatString(sprintf(
			'%s %s',
			$method->isStatic() ? 'Static method' : 'Method',
			$method->getDeclaringClass()->getDisplayName() . '::' . $method->getName() . '()',
		));
		$lowercasedMethodName = SprintfHelper::escapeFormatString(sprintf(
			'%s %s',
			$method->isStatic() ? 'static method' : 'method',
			$method->getDeclaringClass()->getDisplayName() . '::' . $method->getName() . '()',
		));

		return $this->parametersCheck->check(
			ParametersAcceptorSelector::selectFromArgs(
				$scope,
				$node->getArgs(),
				$method->getVariants(),
				$method->getNamedArgumentsVariants(),
			),
			$scope,
			$method->getDeclaringClass()->isBuiltin(),
			$node,
			'staticMethod',
			$method->acceptsNamedArguments(),
			$displayMethodName . ' invoked with %d parameter, %d required.',
			$displayMethodName . ' invoked with %d parameters, %d required.',
			$displayMethodName . ' invoked with %d parameter, at least %d required.',
			$displayMethodName . ' invoked with %d parameters, at least %d required.',
			$displayMethodName . ' invoked with %d parameter, %d-%d required.',
			$displayMethodName . ' invoked with %d parameters, %d-%d required.',
			'%s of ' . $lowercasedMethodName . ' expects %s, %s given.',
			'Result of ' . $lowercasedMethodName . ' (void) is used.',
			'%s of ' . $lowercasedMethodName . ' is passed by reference, so it expects variables only.',
			'Unable to resolve the template type %s in call to ' . $lowercasedMethodName,
			'Missing parameter $%s in call to ' . $lowercasedMethodName . '.',
			'Unknown parameter $%s in call to ' . $lowercasedMethodName . '.',
			'Return type of call to ' . $lowercasedMethodName . ' contains unresolvable type.',
			'%s of ' . $lowercasedMethodName . ' contains unresolvable type.',
			$displayMethodName . ' invoked with %s, but it\'s not allowed because of @no-named-arguments.',
			'Constant %s is not allowed for %s of ' . $lowercasedMethodName . '.',
			'Constants %s cannot be combined for %s of ' . $lowercasedMethodName . '.',
			'Combining constants with | is not allowed for %s of ' . $lowercasedMethodName . '.',
			null,
			$method,
			[],
			$wholeCalleeVariants,
		);
	}

}
