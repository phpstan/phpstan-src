<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\InArrowFunctionNode;
use PHPStan\Rules\FunctionReturnTypeCheck;
use PHPStan\Rules\Rule;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\NeverType;
use function is_array;

/**
 * @implements Rule<InArrowFunctionNode>
 */
#[RegisteredRule(level: 3)]
final class ArrowFunctionReturnTypeRule implements Rule
{

	public function __construct(private FunctionReturnTypeCheck $returnTypeCheck)
	{
	}

	public function getNodeType(): string
	{
		return InArrowFunctionNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if (!$scope->isInAnonymousFunction()) {
			throw new ShouldNotHappenException();
		}

		$returnType = $scope->getAnonymousFunctionReturnType();

		$originalNode = $node->getOriginalNode();
		$isVoidSuperType = $returnType->isVoid();
		if ($originalNode->returnType === null && $isVoidSuperType->yes()) {
			return [];
		}

		$exprType = $scope->getType($originalNode->expr);
		if (
			$returnType instanceof NeverType
			&& $returnType->isExplicit()
			&& $exprType instanceof NeverType
			&& $exprType->isExplicit()
		) {
			return [];
		}

		return $this->returnTypeCheck->checkReturnType(
			$scope,
			$returnType,
			$originalNode->expr,
			$originalNode->expr,
			'Anonymous function should return %s but empty return statement found.',
			'Anonymous function with return type void returns %s but should not return anything.',
			'Anonymous function should return %s but returns %s.',
			'Anonymous function should never return but return statement found.',
			self::yields($originalNode),
		);
	}

	/**
	 * Unlike NodeScanner::nodeIsOrContainsYield(), skips nested functions
	 * because their yields do not make this arrow function a generator.
	 */
	private static function yields(Node $node): bool
	{
		foreach ($node->getSubNodeNames() as $subNodeName) {
			$subNodes = $node->$subNodeName;
			foreach (is_array($subNodes) ? $subNodes : [$subNodes] as $subNode) {
				if (!$subNode instanceof Node || $subNode instanceof Node\FunctionLike) {
					continue;
				}

				if ($subNode instanceof Node\Expr\Yield_ || $subNode instanceof Node\Expr\YieldFrom || self::yields($subNode)) {
					return true;
				}
			}
		}

		return false;
	}

}
