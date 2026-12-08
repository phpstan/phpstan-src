<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use Override;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\VariadicPlaceholder;
use PhpParser\NodeVisitorAbstract;
use function array_merge;

/**
 * Turns `$x |> f(1, ?)` into the call `f(1, $x)` that PHP compiles it into
 * (zend_partial_apply() in zend_compile.c), so the node visitors see the call;
 * ReversePipeTransformerVisitor turns it back into the pipe after them.
 */
final class PipeTransformerVisitor extends NodeVisitorAbstract
{

	public const ORIGINAL_PIPE_ATTRIBUTE_NAME = 'originalPipeAttrs';

	public const ORIGINAL_PLACEHOLDER_ATTRIBUTE_NAME = 'originalPlaceholder';

	public const PIPED_ARG_POSITION_ATTRIBUTE_NAME = 'pipedArgPosition';

	#[Override]
	public function enterNode(Node $node): ?Node
	{
		if (!$node instanceof Node\Expr\BinaryOp\Pipe) {
			return null;
		}

		$right = $node->right;
		if ($right instanceof FuncCall || $right instanceof MethodCall || $right instanceof StaticCall) {
			$position = self::getPipedArgPosition($right);
			if ($position !== null) {
				$args = [];
				$placeholder = null;
				foreach ($right->getRawArgs() as $i => $arg) {
					if ($i === $position) {
						$placeholder = $arg;
						$arg = new Arg($node->left, name: $arg instanceof ArgPlaceholder ? $arg->name : null);
					}
					$args[] = $arg;
				}
				$attributes = array_merge($right->getAttributes(), [
					self::ORIGINAL_PIPE_ATTRIBUTE_NAME => $node->getAttributes(),
					self::ORIGINAL_PLACEHOLDER_ATTRIBUTE_NAME => $placeholder,
					self::PIPED_ARG_POSITION_ATTRIBUTE_NAME => $position,
				]);
				if ($right instanceof FuncCall) {
					return new FuncCall($right->name, $args, $attributes);
				}
				if ($right instanceof MethodCall) {
					return new MethodCall($right->var, $right->name, $args, $attributes);
				}

				return new StaticCall($right->class, $right->name, $args, $attributes);
			}
		}

		return new FuncCall($right, [
			new Arg($node->left),
		], attributes: [
			self::ORIGINAL_PIPE_ATTRIBUTE_NAME => $node->getAttributes(),
		]);
	}

	/**
	 * The position of the only placeholder of a partial application PHP calls directly
	 * on the right side of a pipe, with the piped value in place of the placeholder;
	 * null when the pipe calls the closure the partial application creates.
	 */
	private static function getPipedArgPosition(FuncCall|MethodCall|StaticCall $call): ?int
	{
		if ($call instanceof FuncCall && $call->name instanceof Node\Name && $call->name->toLowerString() === 'assert') {
			// assert() compiles its message argument in a way the direct call does not support
			return null;
		}

		$position = null;
		$hasNamedArgs = false;
		foreach ($call->getRawArgs() as $i => $arg) {
			if (!$arg instanceof VariadicPlaceholder && $arg->name !== null) {
				$hasNamedArgs = true;
			}
			if ($arg instanceof Arg) {
				continue;
			}
			if ($position !== null) {
				// a closure taking several arguments
				return null;
			}
			if ($arg instanceof VariadicPlaceholder && $hasNamedArgs) {
				// in `f(a: 1, ...)`, the piped value would be a positional argument after a named one
				return null;
			}
			$position = $i;
		}

		return $position;
	}

}
