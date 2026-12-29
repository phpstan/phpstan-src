<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler;

use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResult;
use PHPStan\Analyser\ExpressionResultFactory;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\ExprHandler;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Analyser\VariableFlowBuilder;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\FunctionCallableNode;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Node\Printer\ExprPrinter;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Parser\PipeTransformerVisitor;
use PHPStan\Parser\ReversePipeTransformerVisitor;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Type;
use function array_merge;

/**
 * @implements ExprHandler<Pipe>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/PipeHandler.cpp')]
final class PipeHandler implements ExprHandler
{

	public function __construct(
		private ExpressionResultFactory $expressionResultFactory,
	)
	{
	}

	public function supports(Expr $expr): bool
	{
		return $expr instanceof Pipe;
	}

	public function processExpr(NodeScopeResolver $nodeScopeResolver, Stmt $stmt, Expr $expr, MutatingScope $scope, ExpressionResultStorage $storage, callable $nodeCallback, ExpressionContext $context): ExpressionResult
	{
		$rightAttributes = array_merge($expr->right->getAttributes(), ['virtualPipeOperatorCall' => true]);
		unset($rightAttributes[ExprPrinter::ATTRIBUTE_CACHE_KEY]);
		$argAttributes = $expr->getAttribute(ReversePipeTransformerVisitor::ARG_ATTRIBUTES_NAME, []);

		// PHP calls a partial application with one placeholder directly, with the piped
		// value in place of the placeholder (PipeTransformerVisitor), `f(...)` included
		$pipedArgPosition = $expr->getAttribute(PipeTransformerVisitor::PIPED_ARG_POSITION_ATTRIBUTE_NAME);
		$right = $expr->right;
		$firstClassCallableNode = null;
		if ($pipedArgPosition !== null && ($right instanceof FuncCall || $right instanceof MethodCall || $right instanceof StaticCall)) {
			$args = [];
			foreach ($right->getRawArgs() as $i => $arg) {
				if ($i === $pipedArgPosition) {
					$arg = new Arg($expr->left, attributes: $argAttributes, name: $arg instanceof ArgPlaceholder ? $arg->name : null);
				}
				$args[] = $arg;
			}
			if ($right instanceof FuncCall) {
				$callExpr = new FuncCall($right->name, $args, $rightAttributes);
				$firstClassCallableNode = new FunctionCallableNode($right->name, $right);
			} elseif ($right instanceof MethodCall) {
				$callExpr = new MethodCall($right->var, $right->name, $args, $rightAttributes);
				$firstClassCallableNode = new MethodCallableNode($right->var, $right->name, $right);
			} else {
				$callExpr = new StaticCall($right->class, $right->name, $args, $rightAttributes);
				$firstClassCallableNode = new StaticMethodCallableNode($right->class, $right->name, $right);
			}
		} else {
			$callExpr = new FuncCall($right, [
				new Arg($expr->left, attributes: $argAttributes),
			], $rightAttributes);
		}

		if ($firstClassCallableNode !== null) {
			// store a result for $expr->right so node callbacks asking about its
			// type can be resumed. Its closure type lives on the matching
			// *CallableNode, processed here (storage is available, so the result -
			// not the storage - is captured) and read back in the typeCallback.
			$callableNodeResult = $nodeScopeResolver->processExprOnDemand($firstClassCallableNode, $scope, $storage);
			$nodeScopeResolver->storeExpressionResult($storage, $expr->right, $this->expressionResultFactory->create(
				$scope,
				beforeScope: $scope,
				expr: $expr->right,
				variableFlow: $callableNodeResult->getVariableFlow(),
				hasYield: false,
				isAlwaysTerminating: false,
				throwPoints: [],
				impurePoints: [],
				typeCallback: static fn (bool $nativeTypesPromoted): Type => ($nativeTypesPromoted ? $callableNodeResult->getNativeType() : $callableNodeResult->getType()),
				specifyTypesCallback: SpecifiedTypes::emptySpecifyCallback(),
			));
		}

		$callResult = $nodeScopeResolver->processExprNode($stmt, $callExpr, $scope, $storage, $nodeCallback, $context->withoutValueFlow());

		return $this->expressionResultFactory->create(
			$callResult->getScope(),
			beforeScope: $scope,
			expr: $expr,
			variableFlow: VariableFlow::sequence(VariableFlowBuilder::child($expr->left, $storage), VariableFlowBuilder::child($expr->right, $storage), VariableFlowBuilder::effects($expr, $callResult->getThrowPoints(), true, $scope)),
			hasYield: $callResult->hasYield(),
			isAlwaysTerminating: $callResult->isAlwaysTerminating(),
			throwPoints: $callResult->getThrowPoints(),
			impurePoints: $callResult->getImpurePoints(),
			// the pipe evaluates to its rewritten call - read that child's result
			typeCallback: static fn (bool $nativeTypesPromoted): Type => ($nativeTypesPromoted ? $callResult->getNativeType() : $callResult->getType()),
			// and narrows what that call narrows
			specifyTypesCallback: static fn (TypeSpecifierContext $context, bool $nativeTypesPromoted): SpecifiedTypes => $callResult->getSpecifiedTypes($context, $nativeTypesPromoted)->setRootExpr($expr),
			dependencies: $callResult->getDependencies(),
		);
	}

}
