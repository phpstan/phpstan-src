<?php declare(strict_types = 1);

namespace PHPStan\Fixable;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Moves unchanged multi-line statements to another indentation level:
 * `if (unwrap()) { ... }` is replaced with its only statement and `wrap(...);` with `if (true) { wrapped(...); }`.
 *
 * @implements Rule<Stmt>
 */
class ReindentRule implements Rule
{

	public function getNodeType(): string
	{
		return Stmt::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if ($node instanceof Stmt\If_ && self::isCall($node->cond, 'unwrap')) {
			return [
				RuleErrorBuilder::message('Unwrapping.')
					->identifier('tests.reindent')
					->fixNode($node, static fn (Stmt\If_ $if): Stmt => $if->stmts[0])
					->build(),
			];
		}

		if ($node instanceof Stmt\Expression && self::isCall($node->expr, 'wrap')) {
			return [
				RuleErrorBuilder::message('Wrapping.')
					->identifier('tests.reindent')
					->fixNode($node, static function (Stmt\Expression $stmt): Stmt {
						if ($stmt->expr instanceof FuncCall) {
							$stmt->expr->name = new Name('wrapped');
						}

						return new Stmt\If_(new ConstFetch(new Name('true')), ['stmts' => [$stmt]]);
					})
					->build(),
			];
		}

		return [];
	}

	private static function isCall(Expr $expr, string $name): bool
	{
		return $expr instanceof FuncCall && $expr->name instanceof Name && $expr->name->toLowerString() === $name;
	}

}
