<?php declare(strict_types = 1);

namespace PHPStan\Rules\Comparison;

use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Parser\LastConditionVisitor;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Constant\ConstantBooleanType;
use function sprintf;

/**
 * @implements Rule<Node\Stmt\ElseIf_>
 */
#[RegisteredRule(level: 4)]
final class ElseIfConstantConditionRule implements Rule
{

	public function __construct(
		private ConstantConditionRuleHelper $helper,
		private ConstantConditionInTraitHelper $constantConditionInTraitHelper,
		private FunctionCallConstantConditionHelper $functionCallConstantConditionHelper,
		#[AutowiredParameter]
		private bool $treatPhpDocTypesAsCertain,
		#[AutowiredParameter]
		private bool $reportAlwaysTrueInLastCondition,
		#[AutowiredParameter(ref: '%tips.treatPhpDocTypesAsCertain%')]
		private bool $treatPhpDocTypesAsCertainTip,
	)
	{
	}

	public function getNodeType(): string
	{
		return Node\Stmt\ElseIf_::class;
	}

	public function processNode(
		Node $node,
		Scope&NodeCallbackInvoker&CollectedDataEmitter $scope,
	): array
	{
		$exprType = $this->helper->getBooleanType($scope, $node->cond);
		if ($exprType instanceof ConstantBooleanType) {
			$isLast = $node->cond->getAttribute(LastConditionVisitor::ATTRIBUTE_NAME);
			if (!$exprType->getValue() || $isLast !== true || $this->reportAlwaysTrueInLastCondition) {
				$addTip = function (RuleErrorBuilder $ruleErrorBuilder) use ($scope, $node): RuleErrorBuilder {
					if (!$this->treatPhpDocTypesAsCertain) {
						return $ruleErrorBuilder;
					}

					$booleanNativeType = $this->helper->getNativeBooleanType($scope, $node->cond);
					if ($booleanNativeType instanceof ConstantBooleanType) {
						return $ruleErrorBuilder;
					}
					if (!$this->treatPhpDocTypesAsCertainTip) {
						return $ruleErrorBuilder;
					}

					return $ruleErrorBuilder->treatPhpDocTypesAsCertainTip();
				};
				$errorBuilder = $addTip(RuleErrorBuilder::message(sprintf(
					'Elseif condition is always %s.',
					$exprType->getValue() ? 'true' : 'false',
				)))->line($node->cond->getStartLine());

				if ($exprType->getValue() && $isLast === false && !$this->reportAlwaysTrueInLastCondition) {
					$errorBuilder->tip('Remove remaining cases below this one and this error will disappear too.');
				}

				$errorBuilder->identifier(sprintf('elseif.always%s', $exprType->getValue() ? 'True' : 'False'));

				$ruleError = $errorBuilder->build();
				if ($this->functionCallConstantConditionHelper->isTypeCheckCandidate($node->cond)) {
					$this->functionCallConstantConditionHelper->emitFunctionCallError(self::class, $scope, $node->cond, $exprType->getValue(), $ruleError);
					return [];
				}
				if ($scope->isInTrait()) {
					$this->constantConditionInTraitHelper->emitError(self::class, $scope, $node->cond, $exprType->getValue(), $ruleError);
					return [];
				}

				return [$ruleError];
			}
		}

		if ($this->functionCallConstantConditionHelper->isTypeCheckCandidate($node->cond)) {
			$this->functionCallConstantConditionHelper->emitFunctionCallNoError(self::class, $scope, $node->cond);
		} else {
			$this->constantConditionInTraitHelper->emitNoError(self::class, $scope, $node->cond);
		}
		return [];
	}

}
