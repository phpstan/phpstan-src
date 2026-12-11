<?php declare(strict_types = 1);

namespace PHPStan\Rules\Comparison;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\ExpressionResult;
use PHPStan\Analyser\InternalThrowPoint;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\Printer\ExprPrinter;
use PHPStan\Node\TernaryExpressionNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_filter;
use function count;
use function is_float;
use function sprintf;

/**
 * Reports `$a ?: X`, `$cond ? $a : X` and `$cond ? X : $a` when the result is
 * always `$a`: whenever the ternary picks `X`, `$a` already has its value.
 *
 * @implements Rule<TernaryExpressionNode>
 */
#[Conditional(
	attribute: new RegisteredRule(level: 4),
	if: '%featureToggles.unnecessaryTernary%',
)]
final class UnnecessaryTernaryOperatorRule implements Rule
{

	public function __construct(
		private ConstantConditionRuleHelper $helper,
		private ConstantConditionInTraitHelper $constantConditionInTraitHelper,
		private ExprPrinter $exprPrinter,
		#[AutowiredParameter]
		private bool $treatPhpDocTypesAsCertain,
		#[AutowiredParameter(ref: '%tips.treatPhpDocTypesAsCertain%')]
		private bool $treatPhpDocTypesAsCertainTip,
	)
	{
	}

	public function getNodeType(): string
	{
		return TernaryExpressionNode::class;
	}

	public function processNode(Node $node, Scope&NodeCallbackInvoker&CollectedDataEmitter $scope): array
	{
		$ternary = $node->getOriginalExpr();
		$error = $this->check($node, $scope);
		if ($error === null) {
			$this->constantConditionInTraitHelper->emitNoError(self::class, $scope, $ternary);
			return [];
		}

		if ($scope->isInTrait()) {
			$this->constantConditionInTraitHelper->emitError(self::class, $scope, $ternary, true, $error);
			return [];
		}

		return [$error];
	}

	private function check(TernaryExpressionNode $ternaryNode, Scope $scope): ?IdentifierRuleError
	{
		$node = $ternaryNode->getOriginalExpr();

		// TernaryOperatorConstantConditionRule already reports these
		$conditionType = $this->helper->getBooleanType($scope, $node->cond);
		if (count($conditionType->getConstantScalarValues()) === 1) {
			return null;
		}

		$result = $this->findResult($ternaryNode, $scope, !$this->treatPhpDocTypesAsCertain);
		if ($result === null) {
			return null;
		}

		$ruleErrorBuilder = RuleErrorBuilder::message(sprintf(
			$node->if === null
				? 'Short ternary operator ?: is unnecessary because it always results in %s.'
				: 'Ternary operator is unnecessary because it always results in %s.',
			$this->exprPrinter->printExpr($result),
		))->identifier('ternary.unnecessary');

		if (
			$this->treatPhpDocTypesAsCertain
			&& $this->treatPhpDocTypesAsCertainTip
			&& $this->findResult($ternaryNode, $scope, true) === null
		) {
			$ruleErrorBuilder = $ruleErrorBuilder->treatPhpDocTypesAsCertainTip();
		}

		return $ruleErrorBuilder->build();
	}

	/**
	 * The branch the ternary always results in, or null.
	 */
	private function findResult(TernaryExpressionNode $ternaryNode, Scope $scope, bool $native): ?Expr
	{
		$node = $ternaryNode->getOriginalExpr();

		// Without the ternary, the result is evaluated every time, and the
		// condition and the other branch are not evaluated at all.
		if (!$this->isPure($node->else, $ternaryNode->getElseResult(), $scope, $native)) {
			return null;
		}

		if ($this->canHaveFalsyObject($node->cond, $scope, $native)) {
			return null;
		}

		if ($node->if === null) {
			if (!$this->isAlwaysResult($scope->filterByFalseyValue($node->cond), $node->cond, $scope, $node->else, $native)) {
				return null;
			}

			return $node->cond;
		}

		$ifResult = $ternaryNode->getIfResult();
		if ($ifResult === null || !$this->isPure($node->cond, $ternaryNode->getCondResult(), $scope, $native) || !$this->isPure($node->if, $ifResult, $scope, $native)) {
			return null;
		}

		if ($this->isAlwaysResult($scope->filterByFalseyValue($node->cond), $node->if, $scope, $node->else, $native)) {
			return $node->if;
		}
		if ($this->isAlwaysResult($scope->filterByTruthyValue($node->cond), $node->else, $scope, $node->if, $native)) {
			return $node->else;
		}

		return null;
	}

	/**
	 * Whether $result always has the single value of $other in $branchScope,
	 * the scope in which the ternary picks $other.
	 *
	 * Without the ternary, $result also runs in $branchScope. It is safe there
	 * only when $branchScope already tracks it, because the condition or the
	 * code before it evaluated it. A call such as `strlen($s)` in
	 * `$s === false ? 0 : strlen($s)`, a constant that can be missing, or an
	 * offset that can be missing is not tracked.
	 */
	private function isAlwaysResult(Scope $branchScope, Expr $result, Scope $scope, Expr $other, bool $native): bool
	{
		if (!$branchScope->hasExpressionType($result)->yes()) {
			return false;
		}

		$otherType = $native ? $scope->getNativeType($other) : $scope->getType($other);

		// a single value: a union of constants such as 1|-1 is a constant value
		// too, and an enum case is not a constant value
		if (count($otherType->getFiniteTypes()) !== 1) {
			return false;
		}

		// 0.0 === -0.0, so `$f ?: 0.0` turns -0.0 into 0.0
		$otherValues = $otherType->getConstantScalarValues();
		if (count($otherValues) === 1 && is_float($otherValues[0])) {
			return false;
		}

		if ($this->canBeFalsyObject($native ? $scope->getNativeType($result) : $scope->getType($result))) {
			return false;
		}

		// a fresh copy, because the walked node keeps the type it had in its own branch
		$result = (new NodeTraverser(new CloningVisitor()))->traverse([$result])[0];
		if (!$result instanceof Expr) {
			return false;
		}

		$resultType = $native ? $branchScope->getNativeType($result) : $branchScope->getType($result);

		return $resultType->equals($otherType);
	}

	/**
	 * Narrowing treats every object as truthy and as loosely unequal to null,
	 * but an empty SimpleXMLElement or a zero GMP is falsy. Then the scope of
	 * the other branch does not hold all values that reach it. A bool
	 * condition such as `!empty($xml)` or `$xml == null` can hide such an
	 * object, so every part of the condition is checked.
	 */
	private function canHaveFalsyObject(Expr $cond, Scope $scope, bool $native): bool
	{
		return (new NodeFinder())->findFirst([$cond], fn (Node $node): bool => $node instanceof Expr
			&& $this->canBeFalsyObject($native ? $scope->getNativeType($node) : $scope->getType($node))) !== null;
	}

	private function canBeFalsyObject(Type $type): bool
	{
		if ($type->isObject()->no()) {
			return false;
		}

		$falsyObjectType = TypeCombinator::union(new ObjectType('SimpleXMLElement'), new ObjectType('GMP'));

		return TypeCombinator::intersect($type, $falsyObjectType)->getObjectClassNames() !== [];
	}

	/**
	 * Whether evaluating the expression can only produce its value, so that
	 * dropping it or evaluating it once more does not change anything.
	 */
	private function isPure(Expr $expr, ExpressionResult $result, Scope $scope, bool $native): bool
	{
		if (
			$result->getImpurePoints() !== []
			|| array_filter($result->getThrowPoints(), static fn (InternalThrowPoint $throwPoint): bool => $throwPoint->isExplicit()) !== []
			|| $result->hasYield()
		) {
			return false;
		}

		// Writes are not impure points, and a call can throw an Error without
		// one, for example a method call on null. A fetch can run user code
		// without one too: __get(), a property hook or offsetGet().
		return (new NodeFinder())->findFirst([$expr], static fn (Node $node): bool => $node instanceof Expr\Assign
			|| $node instanceof Expr\AssignRef
			|| $node instanceof Expr\AssignOp
			|| $node instanceof Expr\PreInc
			|| $node instanceof Expr\PreDec
			|| $node instanceof Expr\PostInc
			|| $node instanceof Expr\PostDec
			|| $node instanceof Expr\ArrayDimFetch
			|| $node instanceof Expr\PropertyFetch
			|| $node instanceof Expr\NullsafePropertyFetch
			|| $node instanceof Expr\StaticPropertyFetch
			|| $node instanceof Expr\NullsafeMethodCall
			|| ($node instanceof Expr\MethodCall && !self::hasMethod($native ? $scope->getNativeType($node->var) : $scope->getType($node->var), $node->name))
			|| ($node instanceof Expr\FuncCall && $node->name instanceof Expr && !($native ? $scope->getNativeType($node->name) : $scope->getType($node->name))->isCallable()->yes())
			|| ($node instanceof Node\Arg && ($node->byRef || $node->unpack))) === null;
	}

	/**
	 * mixed has every method, but it can also be null.
	 */
	private static function hasMethod(Type $receiverType, Node\Identifier|Expr $name): bool
	{
		return $name instanceof Node\Identifier
			&& $receiverType->isObject()->yes()
			&& $receiverType->hasMethod($name->toString())->yes();
	}

}
