<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\ClassPropertyNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\FileTypeMapper;
use function array_unique;
use function sprintf;

/**
 * @implements Rule<ClassPropertyNode>
 */
#[RegisteredRule(level: 2)]
final class PropertyAssertRule implements Rule
{

	public function __construct(
		private AssertRuleHelper $helper,
		private FileTypeMapper $fileTypeMapper,
	)
	{
	}

	public function getNodeType(): string
	{
		return ClassPropertyNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$phpDoc = $node->getPhpDoc();
		if ($phpDoc === null) {
			return [];
		}

		$classReflection = $node->getClassReflection();
		$resolvedPhpDoc = $this->fileTypeMapper->getResolvedPhpDoc(
			$scope->getFile(),
			$classReflection->getName(),
			$scope->isInTrait() ? $scope->getTraitReflection()->getName() : null,
			null,
			$phpDoc,
		);

		$tagNames = [];
		foreach ($resolvedPhpDoc->getAssertTags() as $assertTag) {
			$tagNames[] = $this->helper->getTagName($assertTag);
		}

		$errors = [];
		foreach (array_unique($tagNames) as $tagName) {
			$error = RuleErrorBuilder::message(sprintf(
				'PHPDoc tag %s above property %s::$%s is not supported.',
				$tagName,
				$classReflection->getDisplayName(),
				$node->getName(),
			))->identifier('assert.property');
			if ($classReflection->getNativeProperty($node->getName())->hasHook('get')) {
				$error->tip('Put it above the get hook instead.');
			}
			$errors[] = $error->build();
		}

		return $errors;
	}

}
