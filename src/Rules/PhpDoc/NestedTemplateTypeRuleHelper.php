<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\PhpDoc\Tag\TemplateTag;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\Generics\TemplateTypeCheck;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ArrayType;
use PHPStan\Type\CallableType;
use PHPStan\Type\ClosureType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Generic\ArrayKeyTemplateHelper;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use function array_fill_keys;
use function array_keys;
use function array_merge;
use function sprintf;

#[AutowiredService]
final class NestedTemplateTypeRuleHelper
{

	public function __construct(
		private TemplateTypeCheck $templateTypeCheck,
	)
	{
	}

	/**
	 * @param array<string, TemplateTag> $functionTemplateTags
	 *
	 * @return list<IdentifierRuleError>
	 */
	public function check(
		Node $node,
		Scope $scope,
		string $location,
		Type $callableType,
		?string $functionName,
		array $functionTemplateTags,
		?ClassReflection $classReflection,
	): array
	{
		$errors = [];

		// the template names of the callable types the traversal is in, with the description of
		// the callable declaring each one
		/** @var array<string, string> $enclosingTemplates */
		$enclosingTemplates = [];

		TypeTraverser::map($callableType, function (Type $type, callable $traverse) use (&$errors, &$enclosingTemplates, $node, $scope, $location, $functionName, $functionTemplateTags, $classReflection) {
			if (!($type instanceof CallableType || $type instanceof ClosureType)) {
				// an array whose key declares a template, as array<K of key-of<Config>, Config[K]>
				$keyTemplate = null;
				if ($type instanceof ArrayType) {
					$keyTemplate = $type->getKeyTemplate();
				} elseif ($type instanceof ConstantArrayType) {
					$unsealedEntryTypes = ($type->isUnsealed()->yes() ? $type->getUnsealedDeclaredTypes() : null);
					$keyTemplate = $unsealedEntryTypes !== null ? ArrayKeyTemplateHelper::findTemplate($unsealedEntryTypes[0]) : null;
				}
				if ($keyTemplate === null) {
					return $traverse($type);
				}

				return $this->checkDeclaredTemplates($type, [$keyTemplate->getName()], 'arrayKey.shadowTemplate', $traverse, $errors, $enclosingTemplates, $location, $functionName, $functionTemplateTags, $classReflection);
			}

			$typeDescription = $type->describe(VerbosityLevel::precise());

			// a callable in another one adds to what is reported for the outer one
			$errors = array_merge($errors, $this->templateTypeCheck->check(
				$scope,
				$node,
				TemplateTypeScope::createWithAnonymousFunction(),
				$type->getTemplateTags(),
				sprintf('PHPDoc tag %s template of %s cannot have existing class %%s as its name.', $location, $typeDescription),
				sprintf('PHPDoc tag %s template of %s cannot have existing type alias %%s as its name.', $location, $typeDescription),
				sprintf('PHPDoc tag %s template %%s of %s has invalid bound type %%s.', $location, $typeDescription),
				sprintf('PHPDoc tag %s template %%s of %s with bound type %%s is not supported.', $location, $typeDescription),
				sprintf('PHPDoc tag %s template %%s of %s has invalid default type %%s.', $location, $typeDescription),
				sprintf('Default type %%s in PHPDoc tag %s template %%s of %s is not subtype of bound type %%s.', $location, $typeDescription),
				sprintf('PHPDoc tag %s template %%s of %s does not have a default type but follows an optional template %%s.', $location, $typeDescription),
				sprintf('PHPDoc tag %s template %%s of %s has a circular %%s: %%s.', $location, $typeDescription),
			));

			return $this->checkDeclaredTemplates($type, array_keys($type->getTemplateTags()), 'callable.shadowTemplate', $traverse, $errors, $enclosingTemplates, $location, $functionName, $functionTemplateTags, $classReflection);
		});

		return $errors;
	}

	/**
	 * Reports the templates a type declares for itself that shadow the ones already in scope,
	 * and traverses into it with them in scope.
	 *
	 * @param list<string> $templateNames
	 * @param 'arrayKey.shadowTemplate'|'callable.shadowTemplate' $identifier
	 * @param callable(Type): Type $traverse
	 * @param list<IdentifierRuleError> $errors
	 * @param array<string, string> $enclosingTemplates
	 * @param array<string, TemplateTag> $functionTemplateTags
	 */
	private function checkDeclaredTemplates(
		Type $type,
		array $templateNames,
		string $identifier,
		callable $traverse,
		array &$errors,
		array &$enclosingTemplates,
		string $location,
		?string $functionName,
		array $functionTemplateTags,
		?ClassReflection $classReflection,
	): Type
	{
		$typeDescription = $type->describe(VerbosityLevel::precise());
		$templateTags = array_fill_keys($templateNames, true);

		$classDescription = null;
		if ($classReflection !== null) {
			$classDescription = $classReflection->getDisplayName();
		}

		if ($functionName !== null) {
			$functionDescription = sprintf('function %s', $functionName);
			if ($classReflection !== null) {
				$functionDescription = sprintf('method %s::%s', $classDescription, $functionName);
			}

			foreach (array_keys($functionTemplateTags) as $name) {
				if (!isset($templateTags[$name])) {
					continue;
				}

				$errors[] = RuleErrorBuilder::message(sprintf(
					'PHPDoc tag %s template %s of %s shadows @template %s for %s.',
					$location,
					$name,
					$typeDescription,
					$name,
					$functionDescription,
				))->identifier($identifier)->build();
			}
		}

		if ($classReflection !== null) {
			foreach (array_keys($classReflection->getTemplateTags()) as $name) {
				if (!isset($templateTags[$name])) {
					continue;
				}

				$errors[] = RuleErrorBuilder::message(sprintf(
					'PHPDoc tag %s template %s of %s shadows @template %s for class %s.',
					$location,
					$name,
					$typeDescription,
					$name,
					$classDescription,
				))->identifier($identifier)->build();
			}
		}

		foreach (array_keys($templateTags) as $name) {
			if (!isset($enclosingTemplates[$name])) {
				continue;
			}

			$errors[] = RuleErrorBuilder::message(sprintf(
				'PHPDoc tag %s template %s of %s shadows template %s of %s.',
				$location,
				$name,
				$typeDescription,
				$name,
				$enclosingTemplates[$name],
			))->identifier($identifier)->build();
		}

		$outerEnclosingTemplates = $enclosingTemplates;
		foreach (array_keys($templateTags) as $name) {
			$enclosingTemplates[$name] = $typeDescription;
		}
		$result = $traverse($type);
		$enclosingTemplates = $outerEnclosingTemplates;

		return $result;
	}

}
