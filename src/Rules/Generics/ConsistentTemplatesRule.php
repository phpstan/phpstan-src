<?php declare(strict_types = 1);

namespace PHPStan\Rules\Generics;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ConsistentTemplatesHelper;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\TemplateTypeVarianceMap;
use PHPStan\Type\VerbosityLevel;
use function array_keys;
use function array_values;
use function count;
use function sprintf;
use function strtolower;
use function ucfirst;

/**
 * A class below one with `@phpstan-consistent-templates` declares the same template
 * types, passes them on in the same order and bounds them at most as tightly.
 *
 * @implements Rule<InClassNode>
 */
#[RegisteredRule(level: 2)]
final class ConsistentTemplatesRule implements Rule
{

	public function __construct(
		private ConsistentTemplatesHelper $consistentTemplatesHelper,
		#[AutowiredParameter(ref: '%featureToggles.checkConsistentTemplates%')]
		private bool $checkConsistentTemplates,
	)
	{
	}

	public function getNodeType(): string
	{
		return InClassNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if (!$this->checkConsistentTemplates) {
			return [];
		}

		$classReflection = $node->getClassReflection();
		if ($classReflection->isAnonymous()) {
			return [];
		}

		$ancestors = array_values($classReflection->getImmediateInterfaces());
		$parent = $classReflection->getParentClass();
		if ($parent !== null) {
			$ancestors = [$parent, ...$ancestors];
		}

		$errors = [];
		foreach ($ancestors as $ancestor) {
			$consistentClass = $this->consistentTemplatesHelper->findConsistentTemplatesClass($ancestor);
			if ($consistentClass === null) {
				continue;
			}

			foreach ($this->check($classReflection, $ancestor, $consistentClass) as $message) {
				$errors[] = RuleErrorBuilder::message($message)
					->identifier('generics.inconsistentTemplates')
					->build();
			}
		}

		return $errors;
	}

	/**
	 * @return list<string>
	 */
	private function check(ClassReflection $classReflection, ClassReflection $ancestor, ClassReflection $consistentClass): array
	{
		$classDescription = sprintf('%s %s', strtolower($classReflection->getClassTypeDescription()), $classReflection->getDisplayName(false));
		$ancestorDescription = sprintf('%s %s with @phpstan-consistent-templates', strtolower($ancestor->getClassTypeDescription()), $ancestor->getDisplayName(false));
		if ($consistentClass->getName() !== $ancestor->getName()) {
			$ancestorDescription .= sprintf(' from %s %s', strtolower($consistentClass->getClassTypeDescription()), $consistentClass->getDisplayName(false));
		}

		$ownNames = array_keys($classReflection->getTemplateTags());
		$ancestorNames = array_keys($ancestor->getTemplateTags());
		if (count($ownNames) !== count($ancestorNames)) {
			return [sprintf(
				'%s declares %d template %s, but %s declares %d.',
				ucfirst($classDescription),
				count($ownNames),
				count($ownNames) === 1 ? 'type' : 'types',
				$ancestorDescription,
				count($ancestorNames),
			)];
		}

		$passed = $classReflection->getAncestorWithClassName($ancestor->getName());
		if ($passed === null) {
			return [];
		}

		$passedTypes = $passed->getActiveTemplateTypeMap();
		$ownTypes = $classReflection->getTemplateTypeMap();
		$ancestorTypes = $ancestor->getTemplateTypeMap();
		$messages = [];
		foreach ($ancestorNames as $i => $ancestorName) {
			$ownName = $ownNames[$i];
			$passedType = $passedTypes->getType($ancestorName);
			if (
				!$passedType instanceof TemplateType
				|| $passedType->getName() !== $ownName
				|| $passedType->getScope()->getClassName() !== $classReflection->getName()
				|| $passedType->getScope()->getFunctionName() !== null
			) {
				return [sprintf(
					'%s does not pass its template types to %s in the order it declares them.',
					ucfirst($classDescription),
					$ancestorDescription,
				)];
			}

			$ownType = $ownTypes->getType($ownName);
			$ancestorType = $ancestorTypes->getType($ancestorName);
			if (!$ownType instanceof TemplateType || !$ancestorType instanceof TemplateType) {
				continue;
			}

			// the ancestor's bound in terms of the own template types
			$ancestorBound = TemplateTypeHelper::resolveTemplateTypes(
				$ancestorType->getBound(),
				$passedTypes,
				TemplateTypeVarianceMap::createEmpty(),
				TemplateTypeVariance::createInvariant(),
			);
			if ($ownType->getBound()->isSuperTypeOf($ancestorBound)->yes()) {
				continue;
			}

			$messages[] = sprintf(
				'Bound type %s of template type %s of %s is narrower than bound type %s of template type %s of %s.',
				$ownType->getBound()->describe(VerbosityLevel::typeOnly()),
				$ownName,
				$classDescription,
				$ancestorBound->describe(VerbosityLevel::typeOnly()),
				$ancestorName,
				$ancestorDescription,
			);
		}

		return $messages;
	}

}
