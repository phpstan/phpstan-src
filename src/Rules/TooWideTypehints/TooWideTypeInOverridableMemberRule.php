<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function array_keys;
use function count;
use function implode;
use function sprintf;

/**
 * Reports the members of a too-wide type of a member that can be overridden in a closed project
 * which neither the member nor the members overriding it use - see OverridableMemberHelper.
 * Removing them from the types keeps the types of the overriding members covariant.
 * In an open project with checkTooWideReturnTypesInProtectedAndPublicMethods, only the members the member uses
 * itself count, the declaration is collected for the fix, see TooWideReturnTypeFixer.
 *
 * @implements Rule<CollectedDataNode>
 */
#[RegisteredRule(level: 4)]
final class TooWideTypeInOverridableMemberRule implements Rule
{

	public function __construct(
		private ?TooWideReturnTypeFixer $fixer = null,
	)
	{
	}

	public function getNodeType(): string
	{
		return CollectedDataNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$declarations = $node->get(TooWideTypeInOverridableMemberCollector::class);
		if ($declarations === []) {
			return [];
		}

		// the members overriding the declarations might not be analysed
		$isOnlyFilesAnalysis = $node->isOnlyFilesAnalysis();

		$usedByOverridingMembers = [];
		$declaredByOverridingMembers = [];
		$memberCounts = [];
		foreach ($node->get(TypeUsedInOverridingMemberCollector::class) as $usages) {
			foreach ($usages as $usage) {
				foreach ($usage['used'] as $i) {
					$usedByOverridingMembers[$usage['kind']][$usage['class']][$usage['member']][$usage['slot']][$i] = true;
				}
				if ($usage['declared'] === null) {
					continue;
				}
				[$phpDocMembers, $nativeMembers, $memberCount] = $usage['declared'];
				$memberCounts[$usage['kind']][$usage['class']][$usage['member']][$usage['slot']][$memberCount] = true;
				foreach ([$phpDocMembers, $nativeMembers] as $j => $declaredMembers) {
					foreach ($declaredMembers as $i) {
						$declaredByOverridingMembers[$usage['kind']][$usage['class']][$usage['member']][$usage['slot']][$j][$i] = true;
					}
				}
			}
		}

		$errors = [];
		foreach ($declarations as $file => $fileDeclarations) {
			foreach ($fileDeclarations as $declaration) {
				// in an open project only what the member uses itself is reported, as without collected data
				if ($isOnlyFilesAnalysis && !$declaration['ownOnly']) {
					continue;
				}

				$key = [$declaration['kind'], $declaration['class'], $declaration['member'], $declaration['slot']];
				$usedByOverriding = $usedByOverridingMembers[$key[0]][$key[1]][$key[2]][$key[3]] ?? [];
				$usedMembers = $declaration['ownOnly'] ? [] : $usedByOverriding;
				foreach ($declaration['used'] as $i) {
					$usedMembers[$i] = true;
				}

				if (count($usedMembers) >= count($declaration['errors'])) {
					continue;
				}

				// the fix keeps what the overriding members return and declare, the overridden type stays as wide as they need
				$fix = null;
				$phpDocKept = [];
				// an overriding member that saw another type of the member, the indexes of its members do not match
				$counts = $memberCounts[$key[0]][$key[1]][$key[2]][$key[3]] ?? [];
				$isConsistent = $counts === [] || array_keys($counts) === [count($declaration['errors'])];
				if ($this->fixer !== null && $declaration['fix'] !== null && !$isOnlyFilesAnalysis && $isConsistent) {
					$declaredByOverriding = $declaredByOverridingMembers[$key[0]][$key[1]][$key[2]][$key[3]] ?? [];
					$phpDocKept = $usedMembers + $usedByOverriding + ($declaredByOverriding[0] ?? []);
					$nativeKept = $phpDocKept + ($declaredByOverriding[1] ?? []);
					foreach ($declaration['fix']['nativeUsed'] as $i) {
						$nativeKept[$i] = true;
					}
					$fix = $this->fixer->createFix($declaration['fix']['plan'], array_keys($phpDocKept), array_keys($nativeKept));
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
					// a member an overriding member still needs is not removed, it is fixed in a later round
					if ($fix !== null && !isset($phpDocKept[$i])) {
						$builder->fixNode(
							TooWideReturnTypeFixer::createFixedNode($declaration['fix']['startPos'], $declaration['fix']['endPos']),
							$fix,
							$declaration['file'] ?? $file,
						);
					}

					$errors[] = $builder->build();
				}
			}
		}

		return $errors;
	}

}
