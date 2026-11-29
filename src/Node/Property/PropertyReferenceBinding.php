<?php declare(strict_types = 1);

namespace PHPStan\Node\Property;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\ClassMethod;
use PHPStan\Reflection\MethodReflection;
use function in_array;
use function is_string;
use function spl_object_id;
use function strtolower;

/**
 * Decides whether binding a property by reference (`$this->prop = &$expr`)
 * lets its value be read through the other side of the reference.
 *
 * Called from the native ClassStatementsGatherer in turbo-ext as well.
 */
final class PropertyReferenceBinding
{

	private const VARIABLE_READING_FUNCTIONS = ['compact', 'get_defined_vars'];

	/**
	 * @param array<ClassMethod> $methods methods gathered so far in the class
	 */
	public static function isReadThroughReference(Expr $referencedExpr, Scope $scope, array $methods): bool
	{
		if (!$referencedExpr instanceof Variable || !is_string($referencedExpr->name)) {
			return true;
		}
		if ($scope->isInAnonymousFunction()) {
			return true;
		}

		$function = $scope->getFunction();
		if (!$function instanceof MethodReflection) {
			return true;
		}

		$methodName = strtolower($function->getName());
		$methodNode = null;
		foreach ($methods as $method) {
			if ($method->getNode()->name->toLowerString() !== $methodName) {
				continue;
			}
			$methodNode = $method->getNode();
		}
		if ($methodNode === null || $methodNode->stmts === null) {
			return true;
		}

		$variableName = $referencedExpr->name;
		foreach ($methodNode->params as $param) {
			if (!$param->var instanceof Variable || $param->var->name !== $variableName) {
				continue;
			}

			// the caller holds the other side of a by-ref parameter
			return $param->byRef;
		}

		// a local variable keeps the value alive only while something else in the method uses it
		// (global/static declarations, closure uses, further reads, passing it on, ...)
		$overwrittenVariables = [];
		$nodeFinder = new NodeFinder();
		foreach ($nodeFinder->findInstanceOf($methodNode->stmts, Assign::class) as $assign) {
			$overwrittenVariables[spl_object_id($assign->var)] = true;
		}

		return $nodeFinder->findFirst($methodNode->stmts, static function (Node $node) use ($referencedExpr, $variableName, $overwrittenVariables): bool {
			if ($node instanceof Variable) {
				if (!is_string($node->name)) {
					return true;
				}

				return $node->name === $variableName
					&& $node !== $referencedExpr
					&& !isset($overwrittenVariables[spl_object_id($node)]);
			}

			return $node instanceof FuncCall
				&& $node->name instanceof Node\Name
				&& in_array($node->name->toLowerString(), self::VARIABLE_READING_FUNCTIONS, true);
		}) !== null;
	}

}
