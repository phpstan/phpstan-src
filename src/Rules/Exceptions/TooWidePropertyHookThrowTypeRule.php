<?php declare(strict_types = 1);

namespace PHPStan\Rules\Exceptions;

use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\PropertyHookReturnStatementsNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\TooWideTypehints\OverridableMemberHelper;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\VerbosityLevel;
use function array_keys;
use function sprintf;
use function ucfirst;

/**
 * @implements Rule<PropertyHookReturnStatementsNode>
 */
#[Conditional(
	attribute: new RegisteredRule(level: 4),
	if: '%exceptions.check.tooWideThrowType%',
)]
final class TooWidePropertyHookThrowTypeRule implements Rule
{

	public function __construct(
		private TooWideThrowTypeCheck $check,
		#[AutowiredParameter(ref: '%checkTooWideThrowTypesInProtectedAndPublicMethods%')]
		private bool $checkProtectedAndPublicMethods,
		private OverridableMemberHelper $overridableMemberHelper,
	)
	{
	}

	public function getNodeType(): string
	{
		return PropertyHookReturnStatementsNode::class;
	}

	public function processNode(Node $node, Scope&CollectedDataEmitter $scope): array
	{
		$statementResult = $node->getStatementResult();
		$hookReflection = $node->getHookReflection();
		$hookName = $hookReflection->getPropertyHookName();
		if ($hookName === null) {
			throw new ShouldNotHappenException();
		}

		$propertyReflection = $node->getPropertyReflection();
		$isClosedProject = $this->overridableMemberHelper->isClosedProject();
		if ($isClosedProject) {
			foreach ($this->overridableMemberHelper->findOverriddenPropertyHooks($node->getClassReflection(), $propertyReflection->getName(), $hookName) as $overriddenProperty) {
				$overriddenThrowType = $overriddenProperty->getHook($hookName)->getThrowType();
				if ($overriddenThrowType === null || $overriddenThrowType->isVoid()->yes()) {
					continue;
				}

				$this->overridableMemberHelper->emitUsage(
					$scope,
					OverridableMemberHelper::KIND_THROWS,
					$overriddenProperty->getDeclaringClass()->getName(),
					OverridableMemberHelper::getPropertyHookKey($overriddenProperty->getName(), $hookName),
					0,
					array_keys($this->check->getUsedMembers($overriddenThrowType, $statementResult->getThrowPoints())),
				);
			}
		}

		$throwType = $hookReflection->getThrowType();
		if ($throwType === null || $throwType->isVoid()->yes()) {
			return [];
		}

		$isOverridable = !$propertyReflection->isPrivate()
			&& !$propertyReflection->getDeclaringClass()->isFinal()
			&& !$propertyReflection->isFinal()->yes()
			&& !$hookReflection->isFinal()->yes();
		if ($isOverridable && !$isClosedProject && !$this->checkProtectedAndPublicMethods) {
			return [];
		}

		$messagePattern = sprintf(
			'%s hook for property %s::$%s has %%s in PHPDoc @throws tag but it\'s not thrown.',
			ucfirst($hookName),
			$hookReflection->getDeclaringClass()->getDisplayName(),
			$hookReflection->getHookedPropertyName(),
		);

		if ($isOverridable && $isClosedProject) {
			$memberErrors = [];
			foreach ($this->check->getMembers($throwType) as $member) {
				$memberErrors[] = [sprintf($messagePattern, $member->describe(VerbosityLevel::typeOnly())), 'throws.unusedType', null];
			}

			$this->overridableMemberHelper->emitDeclaration(
				$scope,
				OverridableMemberHelper::KIND_THROWS,
				$node->getClassReflection()->getName(),
				OverridableMemberHelper::getPropertyHookKey($propertyReflection->getName(), $hookName),
				0,
				$node->getStartLine(),
				array_keys($this->check->getUsedMembers($throwType, $statementResult->getThrowPoints())),
				$memberErrors,
			);

			return [];
		}

		$errors = [];
		foreach ($this->check->check($throwType, $statementResult->getThrowPoints()) as $throwClass) {
			$errors[] = RuleErrorBuilder::message(sprintf($messagePattern, $throwClass))
				->identifier('throws.unusedType')
				->build();
		}

		return $errors;
	}

}
