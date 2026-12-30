<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;

/**
 * Reports the private members of traits no class using the trait uses in a closed project,
 * see PrivateMemberInTraitHelper.
 *
 * @phpstan-import-type MemberUsage from PrivateMemberInTraitHelper
 *
 * @implements Rule<CollectedDataNode>
 */
#[RegisteredRule(level: 4)]
final class UnusedPrivateMemberInTraitRule implements Rule
{

	public function getNodeType(): string
	{
		return CollectedDataNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$declarations = $node->get(PrivateMemberInTraitCollector::class);

		// the other classes using the trait might not be analysed
		if ($declarations === [] || $node->isOnlyFilesAnalysis()) {
			return [];
		}

		$usagesInClasses = [];
		foreach ($node->get(PrivateMemberInTraitUsageCollector::class) as $fileUsages) {
			foreach ($fileUsages as $classUsages) {
				foreach ($classUsages['members'] as $name => $usage) {
					$usagesInClasses[$classUsages['class']][$classUsages['kind']][$name] = $this->mergeUsages(
						$usagesInClasses[$classUsages['class']][$classUsages['kind']][$name] ?? null,
						$usage,
					);
				}
			}
		}

		$members = [];
		$usages = [];
		foreach ($declarations as $fileDeclarations) {
			foreach ($fileDeclarations as $declaration) {
				foreach ($declaration['members'] as $member) {
					$key = $declaration['trait'] . '::' . $member['kind'] . '::' . $member['name'];
					$members[$key] = [$declaration['file'], $member];
					$usages[$key] = $this->mergeUsages(
						$usages[$key] ?? null,
						$usagesInClasses[$declaration['class']][$member['kind']][$member['name']] ?? ['read' => true, 'written' => true, 'uninitialized' => false],
					);
				}
			}
		}

		$errors = [];
		foreach ($members as $key => [$file, $member]) {
			$usage = $usages[$key];
			if ($member['kind'] === PrivateMemberInTraitHelper::KIND_PROPERTY) {
				$builder = UnusedPrivatePropertyRule::createErrorBuilder($member['description'], $usage, $member['readable'], $member['writable']);
			} elseif ($usage['read']) {
				continue;
			} elseif ($member['kind'] === PrivateMemberInTraitHelper::KIND_METHOD) {
				$builder = UnusedPrivateMethodRule::createErrorBuilder($member['description']);
			} else {
				$builder = UnusedPrivateConstantRule::createErrorBuilder($member['description']);
			}

			if ($builder === null) {
				continue;
			}

			$errors[] = $builder->file($file)->line($member['line'])->build();
		}

		return $errors;
	}

	/**
	 * @param MemberUsage|null $a
	 * @param MemberUsage $b
	 * @return MemberUsage
	 */
	private function mergeUsages(?array $a, array $b): array
	{
		if ($a === null) {
			return $b;
		}

		return [
			'read' => $a['read'] || $b['read'],
			'written' => $a['written'] || $b['written'],
			'uninitialized' => $a['uninitialized'] || $b['uninitialized'],
		];
	}

}
