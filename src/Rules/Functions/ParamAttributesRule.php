<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use Attribute;
use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\InArrowFunctionNode;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Node\InClosureNode;
use PHPStan\Node\InFunctionNode;
use PHPStan\Node\InPropertyHookNode;
use PHPStan\Node\VirtualNode;
use PHPStan\Rules\AttributesCheck;
use PHPStan\Rules\MultipleNodeTypesRule;

/**
 * @implements MultipleNodeTypesRule<VirtualNode>
 */
#[RegisteredRule(level: 0)]
final class ParamAttributesRule implements MultipleNodeTypesRule
{

	public function __construct(private AttributesCheck $attributesCheck)
	{
	}

	public function getNodeTypes(): array
	{
		return [InFunctionNode::class, InClassMethodNode::class, InClosureNode::class, InArrowFunctionNode::class, InPropertyHookNode::class];
	}

	public function getNodeType(): string
	{
		return VirtualNode::class;
	}

	public function processNode(Node $node, Scope&NodeCallbackInvoker&CollectedDataEmitter $scope): array
	{
		// Parameters are visited before the function scope knows whether the declaration is deprecated.
		if (
			!$node instanceof InFunctionNode
			&& !$node instanceof InClassMethodNode
			&& !$node instanceof InClosureNode
			&& !$node instanceof InArrowFunctionNode
			&& !$node instanceof InPropertyHookNode
		) {
			return [];
		}

		$errors = [];
		foreach ($node->getOriginalNode()->getParams() as $param) {
			if ($param->attrGroups === []) {
				continue;
			}

			$targetName = 'parameter';
			$targetType = Attribute::TARGET_PARAMETER;
			if ($param->flags !== 0) {
				$targetName = 'parameter or property';
				$targetType |= Attribute::TARGET_PROPERTY;
			}

			foreach ($this->attributesCheck->check($scope, $param->attrGroups, $targetType, $targetName) as $error) {
				$errors[] = $error;
			}
		}

		return $errors;
	}

}
