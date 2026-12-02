<?php declare(strict_types = 1);

namespace PHPStan\Rules\Generics;

use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\GenericStaticType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeApplication;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\TemplateTypeVarianceMap;
use PHPStan\Type\Generic\TypeProjectionHelper;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use ReflectionClass;
use function array_filter;
use function array_keys;
use function array_values;
use function count;
use function implode;
use function sprintf;
use function strtolower;

#[AutowiredService]
final class GenericObjectTypeCheck
{

	/**
	 * @return list<IdentifierRuleError>
	 */
	public function check(
		Type $phpDocType,
		string $classNotGenericMessage,
		string $notEnoughTypesMessage,
		string $extraTypesMessage,
		string $typeIsNotSubtypeMessage,
		string $typeProjectionHasConflictingVarianceMessage,
		string $typeProjectionIsRedundantMessage,
	): array
	{
		$messages = [];
		$genericTypes = [];
		foreach ($this->getGenericTypes($phpDocType) as $genericType) {
			if (!$genericType instanceof TemplateTypeApplication) {
				$genericTypes[] = $genericType;
				continue;
			}

			$application = $genericType;
			$constructor = $application->getConstructor();
			if (!$constructor instanceof TemplateType) {
				continue;
			}

			$classReflection = $application->getApplication()->getClassReflection();
			$classDescription = sprintf('%s %s', strtolower($classReflection->getClassTypeDescription()), $classReflection->getDisplayName(false));
			$messages[] = RuleErrorBuilder::message(sprintf(
				'PHPDoc type %s applies type arguments to template type %s, but its bound %s does not have @phpstan-consistent-templates.',
				(string) $application->toPhpDocNode(),
				$constructor->getName(),
				$classDescription,
			))
				->identifier('generics.inconsistentTemplates')
				->tip(sprintf('Add @phpstan-consistent-templates to the PHPDoc of %s.', $classDescription))
				->build();
		}
		foreach ($genericTypes as $genericType) {
			$classReflection = $genericType->getClassReflection();
			if ($classReflection === null) {
				continue;
			}

			$classLikeDescription = strtolower($classReflection->getClassTypeDescription());
			if (!$classReflection->isGeneric()) {
				$messages[] = RuleErrorBuilder::message(sprintf($classNotGenericMessage, $genericType->describe(VerbosityLevel::typeOnly()), $classLikeDescription, $classReflection->getDisplayName()))
					->identifier('generics.notGeneric')
					->build();
				continue;
			}

			$templateTypes = array_values($classReflection->getTemplateTypeMap()->getTypes());

			$genericTypeTypes = $genericType->getTypes();
			$genericTypeVariances = $genericType->getVariances();
			$templateTypesCount = count($templateTypes);
			$genericTypeTypesCount = count($genericTypeTypes);
			$requiredTemplateTypesCount = count(array_filter($templateTypes, static fn (Type $type) => $type instanceof TemplateType && $type->getDefault() === null));
			if ($requiredTemplateTypesCount > $genericTypeTypesCount) {
				$templateTypesList = implode(', ', array_keys($classReflection->getTemplateTypeMap()->getTypes()));
				if ($requiredTemplateTypesCount !== $templateTypesCount) {
					$templateTypesList .= sprintf(' (%d-%d required).', $requiredTemplateTypesCount, $templateTypesCount);
				}

				$messages[] = RuleErrorBuilder::message(sprintf(
					$notEnoughTypesMessage,
					$genericType->describe(VerbosityLevel::typeOnly()),
					$classLikeDescription,
					$classReflection->getDisplayName(false),
					$templateTypesList,
				))->identifier('generics.lessTypes')->build();
			} elseif ($templateTypesCount < $genericTypeTypesCount) {
				$templateTypesList = implode(', ', array_keys($classReflection->getTemplateTypeMap()->getTypes()));
				if ($requiredTemplateTypesCount !== $templateTypesCount) {
					$templateTypesList .= sprintf(' (%d-%d required)', $requiredTemplateTypesCount, $templateTypesCount);
				}

				$messages[] = RuleErrorBuilder::message(sprintf(
					$extraTypesMessage,
					$genericType->describe(VerbosityLevel::typeOnly()),
					$genericTypeTypesCount,
					$classLikeDescription,
					$classReflection->getDisplayName(false),
					$templateTypesCount,
					$templateTypesList,
				))->identifier('generics.moreTypes')->build();
			}

			for ($i = 0; $i < $templateTypesCount; $i++) {
				if (!isset($genericTypeTypes[$i])) {
					continue;
				}

				$templateType = $templateTypes[$i];
				$genericTypeType = $genericTypeTypes[$i];

				$genericTypeVariance = $genericTypeVariances[$i] ?? TemplateTypeVariance::createInvariant();
				if ($templateType instanceof TemplateType && !$genericTypeVariance->invariant()) {
					if ($genericTypeVariance->equals($templateType->getVariance())) {
						if (
							// allow ReflectionClass<covariant X>
							// so that same code works for PHP 8.3 and 8.4+
							$classReflection->getName() !== ReflectionClass::class
							|| $templateType->getName() !== 'T'
						) {
							$messages[] = RuleErrorBuilder::message(sprintf(
								$typeProjectionIsRedundantMessage,
								TypeProjectionHelper::describe($genericTypeType, $genericTypeVariance, VerbosityLevel::typeOnly()),
								$genericType->describe(VerbosityLevel::typeOnly()),
								$templateType->describe(VerbosityLevel::typeOnly()),
								$classLikeDescription,
								$classReflection->getDisplayName(false),
							))
								->identifier('generics.callSiteVarianceRedundant')
								->tip('You can safely remove the call-site variance annotation.')
								->build();
						}
					} elseif (!$genericTypeVariance->validPosition($templateType->getVariance())) {
						$messages[] = RuleErrorBuilder::message(sprintf(
							$typeProjectionHasConflictingVarianceMessage,
							TypeProjectionHelper::describe($genericTypeType, $genericTypeVariance, VerbosityLevel::typeOnly()),
							$genericType->describe(VerbosityLevel::typeOnly()),
							$templateType->getVariance()->describe(),
							$templateType->describe(VerbosityLevel::typeOnly()),
							$classLikeDescription,
							$classReflection->getDisplayName(false),
						))->identifier('generics.callSiteVarianceConflict')->build();
					}
				}

				$boundType = TemplateTypeHelper::resolveToBounds($templateType);
				if ($templateType instanceof TemplateType) {
					// `T of Builder<T>` takes `QB` when QB is a Builder<QB>
					$boundType = TemplateTypeHelper::resolveTemplateTypes(
						$boundType,
						new TemplateTypeMap([$templateType->getName() => $genericTypeType]),
						TemplateTypeVarianceMap::createEmpty(),
						TemplateTypeVariance::createStatic(),
					);
				}
				if ($boundType->isSuperTypeOf($genericTypeType)->yes()) {
					if (!$templateType instanceof TemplateType) {
						continue;
					}
					$map = $templateType->inferTemplateTypes($genericTypeType);
					for ($j = 0; $j < $templateTypesCount; $j++) {
						if ($i === $j) {
							continue;
						}

						$templateTypes[$j] = TemplateTypeHelper::resolveTemplateTypes(
							$templateTypes[$j],
							$map,
							TemplateTypeVarianceMap::createEmpty(),
							TemplateTypeVariance::createStatic(),
						);
					}
					continue;
				}

				if ($genericTypeVariance->bivariant()) {
					continue;
				}

				$messages[] = RuleErrorBuilder::message(sprintf(
					$typeIsNotSubtypeMessage,
					$genericTypeType->describe(VerbosityLevel::typeOnly()),
					$genericType->describe(VerbosityLevel::typeOnly()),
					$templateType->describe(VerbosityLevel::typeOnly()),
					$classLikeDescription,
					$classReflection->getDisplayName(false),
				))->identifier('generics.notSubtype')->build();
			}
		}

		return $messages;
	}

	/**
	 * The generic types, and the applications of template types to type arguments without consistent templates.
	 *
	 * @return list<GenericObjectType|GenericStaticType|TemplateTypeApplication>
	 */
	private function getGenericTypes(Type $phpDocType): array
	{
		// a generic type references its class, unless it hides in a template default or a late-resolvable type
		if ($phpDocType->getReferencedClasses() === [] && !$phpDocType->hasTemplateOrLateResolvableType()) {
			return [];
		}

		$genericObjectTypes = [];
		TypeTraverser::map($phpDocType, static function (Type $type, callable $traverse) use (&$genericObjectTypes): Type {
			if ($type instanceof TemplateTypeApplication && !$type->isConsistent()) {
				$genericObjectTypes[] = $type;
			}
			if ($type instanceof GenericObjectType || $type instanceof GenericStaticType) {
				$resolvedType = TemplateTypeHelper::resolveToBounds($type);
				if (!$resolvedType instanceof GenericObjectType && !$resolvedType instanceof GenericStaticType) {
					throw new ShouldNotHappenException();
				}
				$genericObjectTypes[] = $resolvedType;
				$traverse($type);
				return $type;
			}
			$traverse($type);
			return $type;
		});

		return $genericObjectTypes;
	}

}
