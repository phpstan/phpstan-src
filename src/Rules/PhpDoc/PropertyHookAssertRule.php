<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\InPropertyHookNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function array_merge;
use function array_unique;
use function sprintf;

/**
 * @implements Rule<InPropertyHookNode>
 */
#[RegisteredRule(level: 2)]
final class PropertyHookAssertRule implements Rule
{

	public function __construct(
		private AssertRuleHelper $helper,
	)
	{
	}

	public function getNodeType(): string
	{
		return InPropertyHookNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$propertyReflection = $node->getPropertyReflection();
		// the scope's hook reflection has no asserts, the property's has them resolved and inherited
		$isSetHook = $node->getOriginalNode()->name->toLowerString() === 'set';
		$hookReflection = $propertyReflection->getHook($isSetHook ? 'set' : 'get');
		$propertyDescription = sprintf('property %s::$%s', $node->getClassReflection()->getDisplayName(), $propertyReflection->getName());

		if ($isSetHook) {
			// a set hook returns void and runs on assignment, there is no result to narrow by
			$tagNames = [];
			foreach ($hookReflection->getAsserts()->getAll() as $assertTag) {
				if (!$assertTag->isExplicit()) {
					// inherited, reported above the overridden hook
					continue;
				}
				$tagNames[] = $this->helper->getTagName($assertTag);
			}

			$errors = [];
			foreach (array_unique($tagNames) as $tagName) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'PHPDoc tag %s above set hook of %s is not supported.',
					$tagName,
					$propertyDescription,
				))->identifier('assert.setHook')->build();
			}

			return $errors;
		}

		return array_merge(
			$this->helper->check($scope, $node, $hookReflection, $hookReflection->getOnlyVariant()),
			$this->helper->checkConditionalAssertsReturnType(
				$hookReflection->getAsserts(),
				$propertyReflection->getReadableType(),
				sprintf('get hook of %s', $propertyDescription),
				'type',
			),
		);
	}

}
