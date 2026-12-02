<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\DependencyInjection\ValidatesStubFiles;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Rules\Rule;
use function array_merge;
use function count;
use function sprintf;

/**
 * @implements Rule<InClassMethodNode>
 */
#[RegisteredRule(level: 2)]
#[ValidatesStubFiles]
final class MethodAssertRule implements Rule
{

	public function __construct(
		private AssertRuleHelper $helper,
		#[AutowiredParameter(ref: '%featureToggles.checkAssertTagsCompatibility%')]
		private bool $checkAssertTagsCompatibility,
	)
	{
	}

	public function getNodeType(): string
	{
		return InClassMethodNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$method = $node->getMethodReflection();
		$variants = $method->getVariants();
		if (count($variants) !== 1) {
			return [];
		}

		$errors = $this->helper->check($scope, $node->getOriginalNode(), $method, $variants[0]);
		if (!$this->checkAssertTagsCompatibility) {
			return $errors;
		}

		return array_merge($errors, $this->helper->checkConditionalAssertsReturnType(
			$method->getAsserts(),
			$variants[0]->getReturnType(),
			sprintf('method %s::%s()', $method->getDeclaringClass()->getDisplayName(), $method->getName()),
			'return type',
		));
	}

}
