<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function sprintf;

/**
 * Reports a private constant of a trait in a closed project when no class that uses the trait uses the constant.
 * In an open project, a class PHPStan does not see can use it, so PrivateConstantInTraitCollector collects nothing.
 *
 * @implements Rule<CollectedDataNode>
 */
#[RegisteredRule(level: 4)]
final class UnusedPrivateConstantInTraitRule implements Rule
{

	public function getNodeType(): string
	{
		return CollectedDataNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$declarations = $node->get(PrivateConstantInTraitCollector::class);

		// the other classes using the trait might not be analysed
		if ($declarations === [] || $node->isOnlyFilesAnalysis()) {
			return [];
		}

		$usedInClasses = [];
		foreach ($node->get(UsedPrivateConstantInTraitCollector::class) as $usages) {
			foreach ($usages as $usage) {
				foreach ($usage['constants'] as $constantName) {
					$usedInClasses[$usage['class']][$constantName] = true;
				}
			}
		}

		$constants = [];
		$usedConstants = [];
		foreach ($declarations as $fileDeclarations) {
			foreach ($fileDeclarations as $declaration) {
				foreach ($declaration['constants'] as $constantName => $line) {
					$constants[$declaration['trait']][$constantName] = [$declaration['file'], $line];
					if (!isset($usedInClasses[$declaration['class']][$constantName])) {
						continue;
					}

					$usedConstants[$declaration['trait']][$constantName] = true;
				}
			}
		}

		$errors = [];
		foreach ($constants as $traitName => $traitConstants) {
			foreach ($traitConstants as $constantName => [$file, $line]) {
				if (isset($usedConstants[$traitName][$constantName])) {
					continue;
				}

				$errors[] = RuleErrorBuilder::message(sprintf('Constant %s::%s is unused.', $traitName, $constantName))
					->file($file)
					->line($line)
					->identifier('classConstant.unused')
					->tip(sprintf('See: %s', 'https://phpstan.org/developing-extensions/always-used-class-constants'))
					->build();
			}
		}

		return $errors;
	}

}
