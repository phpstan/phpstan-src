<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function count;
use function implode;
use function sprintf;

/**
 * Reports the members of a too-wide type of a member that can be overridden in a closed project
 * which neither the member nor the members overriding it use - see OverridableMemberHelper.
 * Removing them from the types keeps the types of the overriding members covariant.
 *
 * @implements Rule<CollectedDataNode>
 */
#[RegisteredRule(level: 4)]
final class TooWideTypeInOverridableMemberRule implements Rule
{

	public function getNodeType(): string
	{
		return CollectedDataNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$declarations = $node->get(TooWideTypeInOverridableMemberCollector::class);
		// the members overriding the declarations might not be analysed
		if ($declarations === [] || $node->isOnlyFilesAnalysis()) {
			return [];
		}

		$usedByOverridingMembers = [];
		foreach ($node->get(TypeUsedInOverridingMemberCollector::class) as $usages) {
			foreach ($usages as $usage) {
				foreach ($usage['used'] as $i) {
					$usedByOverridingMembers[$usage['kind']][$usage['class']][$usage['member']][$usage['slot']][$i] = true;
				}
			}
		}

		$errors = [];
		foreach ($declarations as $file => $fileDeclarations) {
			foreach ($fileDeclarations as $declaration) {
				$usedMembers = $usedByOverridingMembers[$declaration['kind']][$declaration['class']][$declaration['member']][$declaration['slot']] ?? [];
				foreach ($declaration['used'] as $i) {
					$usedMembers[$i] = true;
				}

				if (count($usedMembers) >= count($declaration['errors'])) {
					continue;
				}

				$usedMembersTip = null;
				if ($declaration['usedMembersTip'] !== null) {
					$usedMemberDescriptions = [];
					foreach ($declaration['memberDescriptions'] as $i => $memberDescription) {
						if (!isset($usedMembers[$i])) {
							continue;
						}

						$usedMemberDescriptions[] = $memberDescription;
					}

					$usedMembersTip = sprintf(
						$declaration['usedMembersTip'],
						count($usedMemberDescriptions) === 0 ? 'void' : implode('|', $usedMemberDescriptions),
					);
				}

				foreach ($declaration['errors'] as $i => [$message, $identifier, $tip]) {
					if (isset($usedMembers[$i])) {
						continue;
					}

					$builder = RuleErrorBuilder::message($message)
						->identifier($identifier)
						->file($declaration['file'] ?? $file, $declaration['fileDescription'])
						->line($declaration['line']);
					$tip ??= $usedMembersTip;
					if ($tip !== null) {
						$builder->tip($tip);
					}

					$errors[] = $builder->build();
				}
			}
		}

		return $errors;
	}

}
