<?php declare(strict_types = 1);

namespace FixInvalidPhpDocE2E;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Replaces the PHPDoc of a function with one that closes twice, so the fixed file is not valid PHP.
 *
 * @implements Rule<Function_>
 */
final class BrokenPhpDocRule implements Rule
{

	public function getNodeType(): string
	{
		return Function_::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if ($node->getDocComment() === null) {
			return [];
		}

		return [
			RuleErrorBuilder::message('Break the PHPDoc.')
				->identifier('fixInvalidPhpDocE2E.broken')
				->fixNode($node, static function (Function_ $node): Function_ {
					$node->setDocComment(new Doc("/**\n * @return int */ still in the PHPDoc\n */"));
					return $node;
				})
				->build(),
		];
	}

}
