<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use Override;
use PhpParser\Node;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\VariadicPlaceholder;
use PhpParser\NodeVisitorAbstract;
use function count;

final class ReversePipeTransformerVisitor extends NodeVisitorAbstract
{

	public const ARG_ATTRIBUTES_NAME = 'argAttributes';

	#[Override]
	public function enterNode(Node $node): ?Node
	{
		if (!$node instanceof Node\Expr\FuncCall && !$node instanceof Node\Expr\MethodCall && !$node instanceof Node\Expr\StaticCall) {
			return null;
		}

		$attributes = $node->getAttributes();
		$origPipeAttributes = $attributes[PipeTransformerVisitor::ORIGINAL_PIPE_ATTRIBUTE_NAME] ?? [];
		if ($origPipeAttributes === []) {
			return null;
		}
		unset($attributes[PipeTransformerVisitor::ORIGINAL_PIPE_ATTRIBUTE_NAME]);

		$placeholder = $attributes[PipeTransformerVisitor::ORIGINAL_PLACEHOLDER_ATTRIBUTE_NAME] ?? null;
		if (!$placeholder instanceof ArgPlaceholder && !$placeholder instanceof VariadicPlaceholder) {
			// $x |> $callable
			if (!$node instanceof Node\Expr\FuncCall || $node->isPartialFunctionApplication() || count($node->getArgs()) !== 1 || !$node->name instanceof Node\Expr) {
				return null;
			}
			$origPipeAttributes[self::ARG_ATTRIBUTES_NAME] = $node->getArgs()[0]->getAttributes();

			return new Node\Expr\BinaryOp\Pipe($node->getArgs()[0]->value, $node->name, attributes: $origPipeAttributes);
		}

		// $x |> f(1, ?), which PHP calls as f(1, $x)
		$position = $attributes[PipeTransformerVisitor::PIPED_ARG_POSITION_ATTRIBUTE_NAME];
		unset($attributes[PipeTransformerVisitor::ORIGINAL_PLACEHOLDER_ATTRIBUTE_NAME]);
		unset($attributes[PipeTransformerVisitor::PIPED_ARG_POSITION_ATTRIBUTE_NAME]);
		$args = [];
		$pipedArg = null;
		foreach ($node->getRawArgs() as $i => $arg) {
			if ($i === $position) {
				$pipedArg = $arg;
				$arg = $placeholder;
			}
			$args[] = $arg;
		}
		if (!$pipedArg instanceof Node\Arg) {
			return null;
		}
		$origPipeAttributes[self::ARG_ATTRIBUTES_NAME] = $pipedArg->getAttributes();
		$origPipeAttributes[PipeTransformerVisitor::PIPED_ARG_POSITION_ATTRIBUTE_NAME] = $position;

		if ($node instanceof Node\Expr\FuncCall) {
			$call = new Node\Expr\FuncCall($node->name, $args, $attributes);
		} elseif ($node instanceof Node\Expr\MethodCall) {
			$call = new Node\Expr\MethodCall($node->var, $node->name, $args, $attributes);
		} else {
			$call = new Node\Expr\StaticCall($node->class, $node->name, $args, $attributes);
		}

		return new Node\Expr\BinaryOp\Pipe($pipedArg->value, $call, attributes: $origPipeAttributes);
	}

}
