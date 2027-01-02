<?php declare(strict_types = 1);

namespace PHPStan\Rules\Exceptions;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\TooWideTypehints\OverridableMemberHelper;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;
use function array_diff;
use function array_keys;
use function array_map;
use function count;
use function implode;
use function sprintf;

/**
 * @implements Rule<MethodReturnStatementsNode>
 */
#[Conditional(
	attribute: new RegisteredRule(level: 4),
	if: '%exceptions.check.tooWideThrowType%',
)]
final class TooWideMethodThrowTypeRule implements Rule
{

	public function __construct(
		private FileTypeMapper $fileTypeMapper,
		private TooWideThrowTypeCheck $check,
		#[AutowiredParameter(ref: '%checkTooWideThrowTypesInProtectedAndPublicMethods%')]
		private bool $checkProtectedAndPublicMethods,
		#[AutowiredParameter(ref: '%exceptions.check.tooWideImplicitThrowType%')]
		private bool $tooWideImplicitThrows,
		private OverridableMemberHelper $overridableMemberHelper,
	)
	{
	}

	public function getNodeType(): string
	{
		return MethodReturnStatementsNode::class;
	}

	public function processNode(Node $node, Scope&CollectedDataEmitter $scope): array
	{
		$statementResult = $node->getStatementResult();
		$method = $node->getMethodReflection();
		$isClosedProject = $this->overridableMemberHelper->isClosedProject();
		if ($isClosedProject) {
			foreach ($this->overridableMemberHelper->findOverriddenMethods($node->getClassReflection(), $method->getName()) as $overriddenMethod) {
				$overriddenThrowType = $overriddenMethod->getThrowType();
				if ($overriddenThrowType === null || $overriddenThrowType->isVoid()->yes()) {
					continue;
				}

				$this->overridableMemberHelper->emitUsage(
					$scope,
					OverridableMemberHelper::KIND_THROWS,
					$overriddenMethod->getDeclaringClass()->getName(),
					OverridableMemberHelper::getMethodKey($overriddenMethod->getName()),
					0,
					array_keys($this->check->getUsedMembers($overriddenThrowType, $statementResult->getThrowPoints())),
				);
			}
		}

		$isOverridable = !$method->isPrivate() && !$method->getDeclaringClass()->isFinal() && !$method->isFinal()->yes();
		if ($isOverridable && !$isClosedProject) {
			if (!$this->checkProtectedAndPublicMethods) {
				return [];
			}

			$isFirstDeclaration = $method->getPrototype()->getDeclaringClass() === $method->getDeclaringClass();
			if ($isFirstDeclaration) {
				return [];
			}
		}

		$throwType = $method->getThrowType();
		if ($throwType === null || $throwType->isVoid()->yes()) {
			return [];
		}

		$isThrowTypeExplicit = $this->isThrowTypeExplicit(
			$node->getDocComment(),
			$scope,
			$node->getClassReflection(),
			$method->getName(),
		);

		if (!$isThrowTypeExplicit && !$this->tooWideImplicitThrows) {
			return [];
		}

		$messagePattern = sprintf(
			'Method %s::%s() has %%s in PHPDoc @throws tag but it\'s not thrown.',
			$method->getDeclaringClass()->getDisplayName(),
			$method->getName(),
		);
		$tipPattern = $isThrowTypeExplicit ? null : 'You can narrow the thrown type with PHPDoc tag @throws %s.';

		if ($isOverridable) {
			$members = $this->check->getMembers($throwType);
			$memberDescriptions = [];
			$memberErrors = [];
			foreach ($members as $member) {
				$memberDescription = $member->describe(VerbosityLevel::typeOnly());
				$memberDescriptions[] = $memberDescription;
				$memberErrors[] = [sprintf($messagePattern, $memberDescription), 'throws.unusedType', null];
			}

			$this->overridableMemberHelper->emitDeclaration(
				$scope,
				OverridableMemberHelper::KIND_THROWS,
				$node->getClassReflection()->getName(),
				OverridableMemberHelper::getMethodKey($method->getName()),
				0,
				$node->getStartLine(),
				array_keys($this->check->getUsedMembers($throwType, $statementResult->getThrowPoints())),
				$memberErrors,
				$tipPattern,
				$memberDescriptions,
			);

			return [];
		}

		$unusedThrowClasses = $this->check->check($throwType, $statementResult->getThrowPoints());
		if (count($unusedThrowClasses) === 0) {
			return [];
		}

		$throwClasses = array_map(static fn ($type) => $type->describe(VerbosityLevel::typeOnly()), TypeUtils::flattenTypes($throwType));
		$usedClasses = array_diff($throwClasses, $unusedThrowClasses);

		$errors = [];
		foreach ($unusedThrowClasses as $throwClass) {
			$builder = RuleErrorBuilder::message(sprintf($messagePattern, $throwClass))->identifier('throws.unusedType');

			if ($tipPattern !== null) {
				$builder->tip(sprintf(
					$tipPattern,
					count($usedClasses) === 0 ? 'void' : implode('|', $usedClasses),
				));
			}
			$errors[] = $builder->build();
		}

		return $errors;
	}

	private function isThrowTypeExplicit(?Doc $docComment, Scope $scope, ClassReflection $classReflection, string $methodName): bool
	{
		if ($docComment === null) {
			return false;
		}

		$resolvedPhpDoc = $this->fileTypeMapper->getResolvedPhpDoc(
			$scope->getFile(),
			$classReflection->getName(),
			$scope->isInTrait() ? $scope->getTraitReflection()->getName() : null,
			$methodName,
			$docComment->getText(),
		);

		return $resolvedPhpDoc->getThrowsTag() !== null;
	}

}
