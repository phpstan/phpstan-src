<?php declare(strict_types = 1);

namespace PHPStan\Build;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\VarLikeIdentifier;
use PHPStan\Analyser\Scope;
use PHPStan\File\FileHelper;
use PHPStan\Node\Printer\ExprPrinter;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function count;
use function dirname;
use function is_string;
use function str_starts_with;

/**
 * @implements Rule<If_>
 */
final class MemoizationPropertyRule implements Rule
{

	public function __construct(private FileHelper $fileHelper, private ExprPrinter $exprPrinter, private bool $skipTests = true)
	{
	}

	public function getNodeType(): string
	{
		return If_::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$ifNode = $node;

		if (count($ifNode->stmts) !== 1
			|| !$ifNode->stmts[0] instanceof Expression
			|| count($ifNode->elseifs) !== 0
			|| $ifNode->else !== null
		) {
			return [];
		}

		$checkedExpr = $this->getCheckedExpr($ifNode->cond, $scope);
		if ($checkedExpr === null || !$this->isSupportedExpr($checkedExpr)) {
			return [];
		}

		$ifThenNode = $ifNode->stmts[0]->expr;
		if (!$ifThenNode instanceof Assign) {
			return [];
		}

		if ($this->exprPrinter->printExpr($checkedExpr) !== $this->exprPrinter->printExpr($ifThenNode->var)) {
			return [];
		}

		if ($this->skipTests && str_starts_with($this->fileHelper->normalizePath($scope->getFile()), $this->fileHelper->normalizePath(dirname(__DIR__, 3) . '/tests'))) {
			return [];
		}

		$errorBuilder = RuleErrorBuilder::message('This initializing if statement can be replaced with null coalescing assignment operator (??=).')
			->fixNode($node, static function (If_ $node) {
				$stmt = $node->stmts[0];
				if (!$stmt instanceof Expression || !$stmt->expr instanceof Assign) {
					return $node;
				}

				return new Expression(
					new Coalesce($stmt->expr->var, $stmt->expr->expr),
					['comments' => [...$node->getComments(), ...$stmt->getComments()]],
				);
			})
			->identifier('phpstan.memoizationProperty');

		return [
			$errorBuilder->build(),
		];
	}

	/**
	 * Returns $x from "$x === null" and "!isset($x)"
	 */
	private function getCheckedExpr(Expr $cond, Scope $scope): ?Expr
	{
		if ($cond instanceof Identical) {
			if (!$cond->right instanceof ConstFetch || $cond->right->name->toLowerString() !== 'null') {
				return null;
			}

			return $cond->left;
		}

		if (!$cond instanceof BooleanNot || !$cond->expr instanceof Isset_ || count($cond->expr->vars) !== 1) {
			return null;
		}

		$expr = $cond->expr->vars[0];

		// isset() on ArrayAccess only calls offsetExists(), but ??= checks the value too
		if ($expr instanceof ArrayDimFetch && !$scope->getType($expr->var)->isArray()->yes()) {
			return null;
		}

		return $expr;
	}

	private function isSupportedExpr(Expr $expr): bool
	{
		if ($expr instanceof Variable) {
			return is_string($expr->name);
		}

		if ($expr instanceof PropertyFetch) {
			return $expr->name instanceof Identifier && $this->isSupportedExpr($expr->var);
		}

		if ($expr instanceof StaticPropertyFetch) {
			return $expr->class instanceof Name && $expr->name instanceof VarLikeIdentifier;
		}

		return $expr instanceof ArrayDimFetch && $expr->dim !== null && $this->isSupportedExpr($expr->var);
	}

}
