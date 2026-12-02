<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\ClassPropertyNode;
use PHPStan\PhpDoc\Tag\AssertTag;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\FileTypeMapper;
use function array_merge;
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
		$classReflection = $node->getClassReflection();
		$propertyReflection = $classReflection->getNativeProperty($node->getName());
		$propertyDescription = sprintf('property %s::$%s', $classReflection->getDisplayName(), $node->getName());

		if (!$propertyReflection->hasHook('get')) {
			$phpDoc = $node->getPhpDoc();
			if ($phpDoc === null) {
				return [];
			}

			$resolvedPhpDoc = $this->fileTypeMapper->getResolvedPhpDoc(
				$scope->getFile(),
				$classReflection->getName(),
				$scope->isInTrait() ? $scope->getTraitReflection()->getName() : null,
				null,
				$phpDoc,
			);

			$tagNames = [];
			foreach ($resolvedPhpDoc->getAssertTags() as $assertTag) {
				$tagNames[] = [
					AssertTag::NULL => '@phpstan-assert',
					AssertTag::IF_TRUE => '@phpstan-assert-if-true',
					AssertTag::IF_FALSE => '@phpstan-assert-if-false',
				][$assertTag->getIf()];
			}

			$errors = [];
			foreach (array_unique($tagNames) as $tagName) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'PHPDoc tag %s above %s is supported only on properties with a get hook.',
					$tagName,
					$propertyDescription,
				))->identifier('assert.propertyWithoutGetHook')->build();
			}

			return $errors;
		}

		$getHook = $propertyReflection->getHook('get');

		return array_merge(
			$this->helper->check($scope, $node, $getHook, $getHook->getOnlyVariant()),
			$this->helper->checkConditionalAssertsReturnType(
				$getHook->getAsserts(),
				$propertyReflection->getReadableType(),
				$propertyDescription,
				'type',
			),
		);
	}

}
