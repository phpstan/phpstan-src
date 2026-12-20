<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function sprintf;

/** @implements Rule<InClassMethodNode> */
#[RegisteredRule(level: 0)]
final class FinalPrivateMethodRule implements Rule
{

	public function getNodeType(): string
	{
		return InClassMethodNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$method = $node->getMethodReflection();
		if ($method->getName() === '__construct') {
			return [];
		}

		if ($scope->getPhpVersion()->producesWarningForFinalPrivateMethods()->no()) {
			return [];
		}

		if (!$method->isFinal()->yes() || !$method->isPrivate()) {
			return [];
		}

		$traitReflection = $scope->getTraitReflection();
		if ($traitReflection !== null) {
			$traitMethodName = $node->getOriginalNode()->getAttribute('originalTraitMethodName') ?? $method->getName();
			$traitMethod = $traitReflection->getNativeReflection()->getMethod($traitMethodName);
			// PHP warns when a trait alias makes an already final method private only in some versions
			if (
				$traitMethod->isFinal()
				&& !$traitMethod->isPrivate()
				&& $scope->getPhpVersion()->producesWarningForFinalMethodMadePrivateByTraitAlias()->no()
			) {
				return [];
			}
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'Private method %s::%s() cannot be final as it is never overridden by other classes.',
				$method->getDeclaringClass()->getDisplayName(),
				$method->getName(),
			))->identifier('method.finalPrivate')->build(),
		];
	}

}
