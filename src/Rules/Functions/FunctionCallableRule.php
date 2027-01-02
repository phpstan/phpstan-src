<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\NullsafeOperatorHelper;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Internal\SprintfHelper;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Node\FunctionCallableNode;
use PHPStan\Reflection\PartialFunctionApplicationParameters;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\FunctionCallParametersCheck;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\TrinaryLogic;
use PHPStan\Type\ClosureOrigin;
use PHPStan\Type\ClosureType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;
use function array_merge;
use function array_values;
use function in_array;
use function sprintf;
use function strtolower;

/**
 * @implements Rule<FunctionCallableNode>
 */
#[RegisteredRule(level: 0)]
final class FunctionCallableRule implements Rule
{

	/**
	 * PHP throws "Cannot call %s() dynamically" when these are called through
	 * a closure: a first-class callable of them throws on every call,
	 * a partial application of them already when it is created.
	 */
	private const DYNAMIC_CALL_FORBIDDEN_FUNCTIONS = [
		'compact',
		'extract',
		'func_get_arg',
		'func_get_args',
		'func_num_args',
		'get_defined_vars',
	];

	public function __construct(
		private ReflectionProvider $reflectionProvider,
		private RuleLevelHelper $ruleLevelHelper,
		private FunctionCallParametersCheck $parametersCheck,
		#[AutowiredParameter]
		private bool $checkFunctionNameCase,
		#[AutowiredParameter]
		private bool $reportMaybes,
		#[AutowiredParameter(ref: '%featureToggles.checkUnionReceiverMembers%')]
		private bool $checkUnionReceiverMembers,
	)
	{
	}

	public function getNodeType(): string
	{
		return FunctionCallableNode::class;
	}

	public function processNode(Node $node, Scope&NodeCallbackInvoker&CollectedDataEmitter $scope): array
	{
		if (!$node->getOriginalNode()->isFirstClassCallable()) {
			if (!$scope->getPhpVersion()->supportsPartialFunctionApplication()->yes()) {
				return [
					RuleErrorBuilder::message('Partial function application is supported only on PHP 8.6 and later.')
						->nonIgnorable()
						->identifier('callable.notSupported')
						->build(),
				];
			}
			// compile errors, even when the callee is unknown
			$syntaxErrors = $this->parametersCheck->checkPartialApplicationSyntax($node->getOriginalNode());
			if ($syntaxErrors !== []) {
				return $syntaxErrors;
			}
		} elseif (!$scope->getPhpVersion()->supportsFirstClassCallables()->yes()) {
			return [
				RuleErrorBuilder::message('First-class callables are supported only on PHP 8.1 and later.')
					->nonIgnorable()
					->identifier('callable.notSupported')
					->build(),
			];
		}

		$functionName = $node->getName();
		if ($functionName instanceof Node\Name) {
			$functionNameName = $functionName->toString();
			if ($this->reflectionProvider->hasFunction($functionName, $scope)) {
				$function = $this->reflectionProvider->getFunction($functionName, $scope);
				$errors = [];
				if ($this->checkFunctionNameCase) {
					/** @var string $calledFunctionName */
					$calledFunctionName = $this->reflectionProvider->resolveFunctionName($functionName, $scope);
					if (
						strtolower($function->getName()) === strtolower($calledFunctionName)
						&& $function->getName() !== $calledFunctionName
					) {
						$errorBuilder = RuleErrorBuilder::message(sprintf(
							'Call to function %s() with incorrect case: %s',
							$function->getName(),
							$functionNameName,
						))->identifier('function.nameCase');

						$correctName = FunctionNameCaseHelper::correctCase($functionName, $calledFunctionName, $function->getName());
						if ($correctName !== null) {
							$errorBuilder->fixNode($functionName, static fn () => $correctName);
						}

						$errors[] = $errorBuilder->build();
					}
				}

				if (in_array(strtolower($function->getName()), self::DYNAMIC_CALL_FORBIDDEN_FUNCTIONS, true)) {
					$errors[] = RuleErrorBuilder::message(sprintf(
						$node->getOriginalNode()->isFirstClassCallable()
							? 'Calling the callable created from %s() throws, it cannot be called dynamically.'
							: 'Cannot create callable from %s(), it cannot be called dynamically.',
						$function->getName(),
					))->identifier('callable.notSupported')->build();
				}

				if (!$node->getOriginalNode()->isFirstClassCallable()) {
					$errors = array_merge($errors, $this->parametersCheck->checkPartialApplication(
						PartialFunctionApplicationParameters::selectVariant($node->getArgs(), $function->getVariants(), $function->getNamedArgumentsVariants()),
						$scope,
						$function->isBuiltin(),
						$node->getOriginalNode(),
						'function',
						$function->acceptsNamedArguments(),
						'function ' . SprintfHelper::escapeFormatString($function->getName()),
						$function,
					));
				}

				return $errors;
			}

			if ($scope->isInFunctionExists($functionNameName)) {
				return [];
			}

			return [
				RuleErrorBuilder::message(sprintf('Function %s not found.', $functionNameName))
					->identifier('function.notFound')
					->build(),
			];
		}

		$typeResult = $this->ruleLevelHelper->findTypeToCheck(
			$scope,
			NullsafeOperatorHelper::getNullsafeShortcircuitedExprRespectingScope($scope, $functionName),
			'Creating callable from an unknown class %s.',
			static fn (Type $type): bool => $type->isCallable()->yes(),
		);
		$type = $typeResult->getType();
		if ($type instanceof ErrorType) {
			return $typeResult->getUnknownClassErrors();
		}

		$isCallable = $type->isCallable();
		if ($isCallable->no()) {
			return [
				RuleErrorBuilder::message(
					sprintf('Creating callable from %s but it\'s not a callable.', $type->describe(VerbosityLevel::value())),
				)->identifier('callable.nonCallable')->build(),
			];
		}
		if ($this->reportMaybes && $isCallable->maybe()) {
			return [
				RuleErrorBuilder::message(
					sprintf('Creating callable from %s but it might not be a callable.', $type->describe(VerbosityLevel::value())),
				)->identifier('callable.nonCallable')->build(),
			];
		}

		if ($node->getOriginalNode()->isFirstClassCallable() || !$isCallable->yes()) {
			return [];
		}

		$callableDescription = $type instanceof ClosureType ? 'closure' : sprintf('callable %s', SprintfHelper::escapeFormatString($type->describe(VerbosityLevel::value())));

		// like a call, the application of a union of callables is checked once per member,
		// with the scope narrowed to it
		$members = $this->checkUnionReceiverMembers ? ClosureOrigin::splitCallableUnion($type) : null;
		if ($members === null) {
			return $this->checkPartialApplication($scope, $node, $type, $callableDescription);
		}

		$memberErrors = [];
		foreach ($members as $memberType) {
			$memberScope = $scope->filterByTruthyValue(new Identical($functionName, new TypeExpr($memberType)));
			foreach ($this->checkPartialApplication($memberScope, $node, $memberType, $callableDescription) as $error) {
				$memberErrors[$error->getMessage()] = $error;
			}
		}

		return array_values($memberErrors);
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	private function checkPartialApplication(Scope&NodeCallbackInvoker&CollectedDataEmitter $scope, FunctionCallableNode $node, Type $type, string $callableDescription): array
	{
		$parametersAcceptors = $type->getCallableParametersAcceptors($scope);
		$acceptsNamedArguments = TrinaryLogic::createYes();
		foreach ($parametersAcceptors as $parametersAcceptor) {
			$acceptsNamedArguments = $acceptsNamedArguments->and($parametersAcceptor->acceptsNamedArguments());
		}

		return $this->parametersCheck->checkPartialApplication(
			PartialFunctionApplicationParameters::selectVariant($node->getArgs(), $parametersAcceptors, null),
			$scope,
			false,
			$node->getOriginalNode(),
			'callable',
			$acceptsNamedArguments,
			$callableDescription,
			null,
		);
	}

}
