<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use Override;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Turbo\ShadowedByTurboExtension;

/**
 * Marks a closure/arrow function written directly as an argument of a call,
 * so that the parameter it is passed to tells whether it runs during the call.
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/CallbackArgVisitor.cpp')]
final class CallbackArgVisitor extends NodeVisitorAbstract
{

	public const ATTRIBUTE_NAME = 'isCallbackArg';

	#[Override]
	public function enterNode(Node $node): ?Node
	{
		if (!$node instanceof Node\Expr\CallLike || $node->isPartialFunctionApplication()) {
			return null;
		}

		foreach ($node->getArgs() as $arg) {
			if (!$arg->value instanceof Node\Expr\Closure && !$arg->value instanceof Node\Expr\ArrowFunction) {
				continue;
			}

			$arg->value->setAttribute(self::ATTRIBUTE_NAME, true);
		}

		return null;
	}

}
